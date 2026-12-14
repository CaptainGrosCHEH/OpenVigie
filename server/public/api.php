<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// API des agents. Toutes les requêtes sont en POST JSON.
// Authentification : en-têtes X-Agent-Id, X-Timestamp, X-Signature
//   X-Signature = hex( HMAC-SHA256( secret, timestamp + "." + corps ) )

define('PARC_API', true);
require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function api_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_err(string $msg, int $code = 400): never
{
    api_out(['ok' => false, 'error' => $msg], $code);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') api_err('POST requis', 405);

$action = (string)($_GET['a'] ?? '');
if (maintenance_on()) {
    header('Retry-After: 120');
    api_err('Serveur en maintenance (migration de la base de données), réessayez dans quelques minutes.', 503);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 64 * 1048576) api_err('Requête trop volumineuse', 413);
$body = (string)file_get_contents('php://input', false, null, 0, 64 * 1048576 + 1);
$data = $body !== '' ? json_decode($body, true) : [];
if (!is_array($data)) api_err('JSON invalide');

$platform = static fn($p) => in_array($p, ['windows', 'linux', 'macos'], true) ? $p : 'linux';

// ------------------------------------------------------------------ enrôlement
if ($action === 'enroll') {
    $token = (string)($data['token'] ?? '');
    if ($token === '' || !hash_equals((string)setting('enroll_token'), $token)) {
        usleep(500000);
        api_err('Jeton d\'enrôlement invalide', 403);
    }
    $machineId = substr((string)($data['machine_id'] ?? ''), 0, 128);
    $hostname = clean_hostname((string)($data['hostname'] ?? ''));
    $uuid = uuid4();
    $secret = bin2hex(random_bytes(32));
    $legacyId = substr((string)($data['legacy_id'] ?? ''), 0, 128);
    $existing = enroll_match($machineId, $legacyId, $hostname);
    $fields = [
        'uuid' => $uuid, 'secret' => $secret, 'machine_id' => $machineId ?: null,
        'hostname' => $hostname, 'platform' => $platform($data['platform'] ?? ''),
        'os_name' => substr((string)($data['os_name'] ?? ''), 0, 255),
        'arch' => substr((string)($data['arch'] ?? ''), 0, 20),
        'agent_version' => substr((string)($data['agent_version'] ?? ''), 0, 32),
        'ip' => substr((string)($data['ip'] ?? ''), 0, 64), 'public_ip' => client_ip(),
        'last_seen' => time(),
    ];
    if ($existing) {
        // réinstallation sur la même machine : on conserve l'historique et les groupes
        db_update('agents', $fields, 'id = ?', [$existing['id']]);
        $id = (int)$existing['id'];
        // réinstallation après une désinstallation : alerte close, surveillance « hors ligne » rétablie
        if (val("SELECT 1 FROM alerts WHERE agent_id = ? AND type = 'uninstalled' AND resolved_at IS NULL", [$id])) {
            alert_resolve($id, 'uninstalled');
            db_update('agents', ['offline_minutes' => null], 'id = ?', [$id]);
        }
        alert_raise($id, 'reenroll', 'Poste réenrôlé depuis ' . client_ip() . ' : normal après une réinstallation de l\'agent, sinon vérifiez (jeton d\'enrôlement divulgué ?)', 'warning');
    } else {
        $id = db_insert('agents', $fields + ['enrolled_at' => time()]);
    }
    db_insert('audit_log', ['ts' => time(), 'username' => 'agent', 'ip' => client_ip(),
        'action' => 'agent.enroll', 'details' => "$hostname (#$id)" . ($existing ? ' — réenrôlement' : '')]);
    api_out(['ok' => true, 'agent_id' => $uuid, 'secret' => $secret, 'signing' => ['pub' => signing_pub(), 'chain' => signing_chain()]]);
}

// ------------------------------------------------------------------ authentification
$uuid = (string)($_SERVER['HTTP_X_AGENT_ID'] ?? '');
$ts = (string)($_SERVER['HTTP_X_TIMESTAMP'] ?? '');
$sig = strtolower((string)($_SERVER['HTTP_X_SIGNATURE'] ?? ''));
$agent = $uuid !== '' ? row('SELECT * FROM agents WHERE uuid = ?', [$uuid]) : null;
if (!$agent) api_err('Agent inconnu — réenrôlement nécessaire', 401);
if (!ctype_digit($ts) || abs(time() - (int)$ts) > (int)cfg('clock_skew', 300)) api_err('Horodatage invalide (horloge du poste ?)', 401);
if (!hash_equals(hash_hmac('sha256', $ts . '.' . $body, $agent['secret']), $sig)) api_err('Signature invalide', 401);
$aid = (int)$agent['id'];

switch ($action) {

    // -------------------------------------------------------------- heartbeat
    case 'heartbeat':
        $num = static fn($v) => is_numeric($v) ? round((float)$v, 2) : null;
        $upd = [
            'hostname' => isset($data['hostname']) ? clean_hostname((string)$data['hostname']) : $agent['hostname'],
            'platform' => $platform($data['platform'] ?? $agent['platform']),
            'os_name' => substr((string)($data['os_name'] ?? $agent['os_name']), 0, 255),
            'os_version' => substr((string)($data['os_version'] ?? $agent['os_version']), 0, 100),
            'arch' => substr((string)($data['arch'] ?? $agent['arch']), 0, 20),
            'ip' => substr((string)($data['ip'] ?? ''), 0, 64),
            'mac' => substr((string)($data['mac'] ?? ''), 0, 64),
            'public_ip' => client_ip(),
            'logged_user' => substr((string)($data['logged_user'] ?? ''), 0, 255),
            'agent_version' => substr((string)($data['agent_version'] ?? ''), 0, 32),
            'cpu_pct' => $num($data['cpu'] ?? null),
            'mem_pct' => $num($data['mem'] ?? null),
            'disk_pct' => $num($data['disk'] ?? null),
            'uptime' => isset($data['uptime']) ? (int)$data['uptime'] : null,
            'mem_used' => isset($data['mem_used']) ? (int)$data['mem_used'] : null,
            'mem_total' => isset($data['mem_total']) ? (int)$data['mem_total'] : null,
            'net_rx' => $num($data['net_rx'] ?? null),
            'net_tx' => $num($data['net_tx'] ?? null),
            'last_seen' => time(),
            'signing_fp' => substr((string)($data['signing_fp'] ?? ''), 0, 64),
        ];
        if (is_array($data['volumes'] ?? null)) {
            $vols = [];
            foreach (array_slice($data['volumes'], 0, 32) as $v) {
                $vols[] = ['mount' => substr((string)($v['mount'] ?? ''), 0, 120), 'fs' => substr((string)($v['fs'] ?? ''), 0, 20),
                    'size' => (int)($v['size'] ?? 0), 'free' => (int)($v['free'] ?? 0)];
            }
            $upd['volumes'] = json_encode($vols);
        }
        $rd = is_array($data['rustdesk'] ?? null) ? $data['rustdesk'] : [];
        if (!empty($rd['id'])) $upd['rustdesk_id'] = substr(preg_replace('/\s+/', '', (string)$rd['id']), 0, 32);
        $upd['rustdesk_hash'] = substr((string)($rd['hash'] ?? ''), 0, 64);
        $upd['rustdesk_installed'] = !empty($rd['installed']) ? 1 : 0;
        if (empty($rd['installed'])) $upd['rustdesk_id'] = null;

        // une mesure par contact (60 s par défaut, 5 s en mode temps réel)
        if (!$agent['last_metric_at'] || $agent['last_metric_at'] <= time() - 2) {
            db_insert('metrics', ['agent_id' => $aid, 'ts' => time(), 'cpu' => $upd['cpu_pct'], 'mem' => $upd['mem_pct'],
                'disk' => $upd['disk_pct'], 'net_rx' => $upd['net_rx'], 'net_tx' => $upd['net_tx'], 'mem_used' => $upd['mem_used']]);
            $upd['last_metric_at'] = time();
        }
        // OU Active Directory remontée par l'agent (Windows) : groupe d'OU mis à jour sans attendre l'inventaire
        $newDn = substr(trim((string)($data['ad_dn'] ?? '')), 0, 512);
        if ($newDn !== '' && strcasecmp($newDn, (string)$agent['ad_dn']) !== 0) {
            $upd['ad_dn'] = $newDn;
        }
        db_update('agents', $upd, 'id = ?', [$aid]);
        if (isset($upd['ad_dn'])) {
            assign_ad_ou($aid, $newDn, 'ad_dn');
            recompute_rule_groups(); // les règles « OU » en dépendent
        }
        $agent = array_merge($agent, $upd);

        // alertes immédiates
        alert_resolve($aid, 'offline');
        $thr = (float)setting('disk_threshold', 90);
        if ($upd['disk_pct'] !== null && $upd['disk_pct'] >= $thr) {
            alert_raise($aid, 'disk', 'Disque plein à ' . round($upd['disk_pct']) . ' %', $upd['disk_pct'] >= 97 ? 'critical' : 'warning');
        } elseif ($upd['disk_pct'] !== null) {
            alert_resolve($aid, 'disk');
        }
        // services surveillés : {"nom": true|false}
        foreach ((array)($data['services'] ?? []) as $svc => $running) {
            $type = 'svc_' . substr(md5(strtolower((string)$svc)), 0, 8);
            if ($running) alert_resolve($aid, $type);
            else alert_raise($aid, $type, 'Service arrêté : ' . $svc);
        }

        // tâches en attente
        $tasks = [];
        foreach (rows("SELECT * FROM tasks WHERE agent_id = ? AND status = 'pending' ORDER BY id LIMIT 20", [$aid]) as $t) {
            $item = ['id' => (int)$t['id'], 'type' => $t['type'], 'payload' => json_decode((string)$t['payload'], true) ?: new stdClass()];
            if ($t['sign_id'] && ($sr = row("SELECT envelope, sig FROM sign_requests WHERE id = ? AND status = 'signed'", [$t['sign_id']]))) {
                $item['blob'] = $sr['envelope'];
                $item['sig'] = $sr['sig'];
            }
            if ($t['package_id']) {
                $p = row('SELECT * FROM packages WHERE id = ?', [$t['package_id']]);
                if (!$p) {
                    db_update('tasks', ['status' => 'failed', 'output' => 'Paquet supprimé', 'done_at' => time()], 'id = ?', [$t['id']]);
                    continue;
                }
                $item['package'] = package_for_agent($p);
            }
            $tasks[] = $item;
            db_update('tasks', ['status' => 'sent', 'sent_at' => time()], 'id = ?', [$t['id']]);
        }

        // RustDesk : configuration souhaitée (mot de passe géré même sans serveur RustDesk personnel)
        $rustdesk = null;
        if (!empty($rd['installed'])) {
            $managePw = setting('rustdesk_manage_pw', '1') === '1';
            $pw = dec($agent['rustdesk_password']);
            if ($managePw && $pw === '') {
                $pw = rand_str(14);
                db_update('agents', ['rustdesk_password' => enc($pw)], 'id = ?', [$aid]);
            }
            $cfg = [
                'host' => (string)setting('rustdesk_host', ''),
                'relay' => (string)setting('rustdesk_relay', ''),
                'api' => (string)setting('rustdesk_api', ''),
                'key' => (string)setting('rustdesk_key', ''),
                'password' => $managePw ? $pw : '',
            ];
            if (signing_enabled() && rustdesk_signed()) {
                $cfg['blob'] = (string)setting('rustdesk_blob');
                $cfg['sig'] = (string)setting('rustdesk_sig');
            }
            $cfg['hash'] = substr(hash('sha256', json_encode($cfg)), 0, 32);
            if (($cfg['host'] !== '' || $cfg['password'] !== '') && $cfg['hash'] !== $upd['rustdesk_hash']) $rustdesk = $cfg;
        }
        if (isset($rd['apply_log']) && $rd['apply_log'] !== '') {
            db_update('agents', ['rustdesk_log' => mb_substr(utf8_clean((string)$rd['apply_log']), 0, 2000)], 'id = ?', [$aid]);
        }

        // mise à jour de l'agent
        $update = null;
        $verFile = cfg('agent_dir') . '/VERSION';
        if (is_file($verFile) && setting('agent_autoupdate', '1') === '1') {
            $latest = trim((string)file_get_contents($verFile));
            $bin = agent_bin_path($agent);
            if ($latest !== '' && $latest !== $upd['agent_version'] && is_file($bin)) {
                $update = ['version' => $latest, 'sha256' => file_sha256_cached($bin), 'size' => filesize($bin)];
                if (signing_enabled() && agent_release_signed()) {
                    $update['blob'] = (string)setting('agent_release_blob');
                    $update['sig'] = (string)setting('agent_release_sig');
                }
            }
        }

        // liste des processus : relevée seulement pendant qu'un technicien la consulte
        if (isset($data['processes']) && is_array($data['processes'])) {
            $plist = [];
            foreach (array_slice($data['processes'], 0, 1500) as $p) {
                if (!is_array($p)) continue;
                $plist[] = [(int)($p['pid'] ?? 0), mb_substr(utf8_clean((string)($p['name'] ?? '')), 0, 120),
                    mb_substr(utf8_clean((string)($p['user'] ?? '')), 0, 80), max(0, (int)($p['mem'] ?? 0)),
                    round((float)($p['cpu'] ?? -1), 1), max(0, (int)($p['thr'] ?? 0))];
            }
            $pjson = json_encode($plist, JSON_UNESCAPED_UNICODE);
            if (db_update('agent_processes', ['ts' => time(), 'data' => $pjson], 'agent_id = ?', [$aid]) === 0
                && !val('SELECT 1 FROM agent_processes WHERE agent_id = ?', [$aid])) {
                db_insert('agent_processes', ['agent_id' => $aid, 'ts' => time(), 'data' => $pjson]);
            }
        }

        $cancel = array_map('intval', array_column(rows("SELECT id FROM tasks WHERE agent_id = ? AND status = 'cancelling'", [$aid]), 'id'));
        $live = (int)($agent['live_until'] ?? 0) > time();
        api_out([
            'ok' => true,
            'interval' => $live ? 5 : max(15, (int)setting('heartbeat_interval', 60)),
            'policy_interval' => max(1, (int)setting('policy_interval', 15)),
            'inventory_hours' => max(1, (int)setting('inventory_hours', 24)),
            'spread' => deploy_spread(),
            'policy_hash' => policy_hash($agent),
            'tasks' => $tasks,
            'cancel' => $cancel,
            'rustdesk' => $rustdesk,
            'update' => $update,
            'updates' => update_config(),
            'signing' => ['pub' => signing_pub(), 'chain' => signing_chain()],
            'processes' => (int)($agent['proc_until'] ?? 0) > time(),
            'watch_services' => array_values(array_filter(array_map('trim',
                explode(',', (string)setting('watch_services_' . $agent['platform'], ''))))),
        ]);

    // -------------------------------------------------------------- inventaire
    case 'inventory':
        // identifiant matériel (agents enrôlés avant 0.7.3 : fiche identifiée par MachineGuid, partagé par les clones)
        $hw = substr((string)($data['machine_id'] ?? ''), 0, 128);
        if (str_starts_with($hw, 'hw:') && $hw !== (string)$agent['machine_id']
            && !val('SELECT 1 FROM agents WHERE machine_id = ? AND id <> ?', [$hw, $aid])) {
            db_update('agents', ['machine_id' => $hw], 'id = ?', [$aid]);
        }
        $inv = $data;
        $software = is_array($inv['software'] ?? null) ? $inv['software'] : [];
        unset($inv['software']);
        $platform = (string)val('SELECT platform FROM agents WHERE id = ?', [$aid]);
        db_tx(function () use ($aid, $inv, $software, $platform) {
            q('DELETE FROM software WHERE agent_id = ?', [$aid]);
            $seen = [];
            foreach ($software as $s) {
                $name = trim(utf8_clean((string)($s['name'] ?? '')));
                if ($name === '') continue;
                $ver = substr(trim(utf8_clean((string)($s['version'] ?? ''))), 0, 128);
                $k = strtolower($name . '|' . $ver);
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $pub = mb_substr(trim(utf8_clean((string)($s['publisher'] ?? ''))), 0, 255);
                $sys = isset($s['system']) ? (bool)$s['system'] : software_is_system($platform, $name, $pub);
                db_insert('software', ['agent_id' => $aid, 'name' => mb_substr($name, 0, 255), 'version' => $ver, 'publisher' => $pub, 'is_system' => $sys ? 1 : 0]);
            }
            $errs = array_slice(array_map('strval', (array)($inv['inventory_errors'] ?? [])), 0, 30);
            $upd = ['inventory' => json_encode($inv, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'inventory_at' => time(),
                'inventory_error' => $errs ? mb_substr(implode("\n", $errs), 0, 8000) : null];
            if (!empty($inv['ad_dn'])) $upd['ad_dn'] = substr((string)$inv['ad_dn'], 0, 512);
            $upd += hardware_columns($inv);
            db_update('agents', $upd, 'id = ?', [$aid]);
        });
        if (!empty($inv['ad_dn'])) assign_ad_ou($aid, (string)$inv['ad_dn'], 'ad_dn');
        recompute_rule_groups(); // règles « modèle » et « logiciel installé »
        api_out(['ok' => true, 'software' => count($software)]);

    // -------------------------------------------------------------- politique de déploiement
    case 'policy':
        api_out(['ok' => true, 'hash' => policy_hash($agent), 'packages' => policy_for_agent($agent)]);

    // -------------------------------------------------------------- mises à jour des logiciels
    case 'updates':
        $now = time();
        db_tx(function () use ($aid, $data, $now) {
            foreach ((array)($data['packages'] ?? []) as $it) {
                $pid = (int)($it['package_id'] ?? 0);
                $p = $pid ? row('SELECT id, kind, ref FROM packages WHERE id = ?', [$pid]) : null;
                if (!$p) continue;
                if (empty($it['available'])) {
                    q('DELETE FROM package_updates WHERE agent_id = ? AND package_id = ?', [$aid, $pid]);
                    continue;
                }
                $detail = mb_substr(utf8_clean((string)($it['detail'] ?? '')), 0, 500);
                [$from, $to] = parse_update_detail($p, $detail);
                $set = ['detail' => $detail, 'installed' => mb_substr($from, 0, 100), 'available' => mb_substr($to, 0, 100)];
                if (db_update('package_updates', $set, 'agent_id = ? AND package_id = ?', [$aid, $pid]) === 0
                    && !val('SELECT 1 FROM package_updates WHERE agent_id = ? AND package_id = ?', [$aid, $pid])) {
                    db_insert('package_updates', $set + ['agent_id' => $aid, 'package_id' => $pid, 'detected_at' => $now, 'failures' => 0]);
                }
            }
            q('DELETE FROM software_updates WHERE agent_id = ?', [$aid]);
            $list = array_slice((array)($data['list'] ?? []), 0, 500);
            foreach ($list as $u) {
                db_insert('software_updates', ['agent_id' => $aid, 'name' => mb_substr(utf8_clean((string)($u['name'] ?? '')), 0, 255),
                    'ref' => mb_substr((string)($u['id'] ?? ''), 0, 255), 'version' => mb_substr((string)($u['version'] ?? ''), 0, 100),
                    'available' => mb_substr((string)($u['available'] ?? ''), 0, 100), 'source' => mb_substr((string)($u['source'] ?? ''), 0, 20)]);
            }
            db_update('agents', ['updates_at' => $now], 'id = ?', [$aid]);
        });
        recount_updates($aid);
        api_out(['ok' => true]);

    case 'update_result':
        foreach ((array)($data['items'] ?? []) as $it) {
            $pid = (int)($it['package_id'] ?? 0);
            $p = $pid ? row('SELECT id, name FROM packages WHERE id = ?', [$pid]) : null;
            if (!$p) continue;
            $ok = ($it['result'] ?? '') === 'success';
            $out = truncate_text(utf8_clean((string)($it['output'] ?? '')));
            if ($ok) {
                q('DELETE FROM package_updates WHERE agent_id = ? AND package_id = ?', [$aid, $pid]);
            } else {
                q('UPDATE package_updates SET failures = COALESCE(failures, 0) + 1, last_error = ? WHERE agent_id = ? AND package_id = ?',
                    [mb_substr($out, -2000), $aid, $pid]);
            }
            recount_updates($aid);
            db_insert('tasks', [
                'agent_id' => $aid, 'type' => 'update', 'package_id' => $pid,
                'payload' => json_encode(['name' => $p['name'], 'detail' => (string)($it['detail'] ?? ''), 'trigger' => (string)($it['trigger'] ?? '')], JSON_UNESCAPED_UNICODE),
                'status' => $ok ? 'success' : 'failed', 'created_at' => time(), 'created_by' => 'auto · ' . mb_substr((string)($it['trigger'] ?? ''), 0, 40),
                'sent_at' => time(), 'done_at' => time(), 'exit_code' => isset($it['exit_code']) ? (int)$it['exit_code'] : null, 'output' => $out,
            ]);
        }
        api_out(['ok' => true]);

    case 'report':
        foreach ((array)($data['items'] ?? []) as $it) {
            $pid = (int)($it['package_id'] ?? 0);
            $act = ($it['action'] ?? '') === 'uninstall' ? 'uninstall' : 'install';
            $res = in_array($it['result'] ?? '', ['compliant', 'success', 'failed', 'scheduled', 'interrupted'], true) ? $it['result'] : 'failed';
            if (!$pid || !val('SELECT 1 FROM packages WHERE id = ?', [$pid])) continue;
            $out = truncate_text(utf8_clean((string)($it['output'] ?? '')));
            record_package_result($aid, $pid, $act, $res, isset($it['exit_code']) ? (int)$it['exit_code'] : null, $out);
            if ($res !== 'compliant' && $res !== 'scheduled') {
                $trig = mb_substr((string)($it['trigger'] ?? ''), 0, 40);
                db_insert('tasks', [
                    'agent_id' => $aid, 'type' => 'policy', 'package_id' => $pid,
                    'payload' => json_encode(['action' => $act, 'trigger' => $trig], JSON_UNESCAPED_UNICODE), 'status' => $res === 'success' ? 'success' : 'failed',
                    'created_at' => time(), 'created_by' => 'politique' . ($trig !== '' ? ' · ' . $trig : ''), 'sent_at' => time(), 'done_at' => time(),
                    'exit_code' => isset($it['exit_code']) ? (int)$it['exit_code'] : null, 'output' => $out,
                ]);
            }
        }
        api_out(['ok' => true]);

    // -------------------------------------------------------------- agent désinstallé sur le poste
    case 'goodbye':
        $who = mb_substr(preg_replace('/[^\p{L}\p{N}._@\\ -]/u', '', utf8_clean((string)($data['user'] ?? ''))), 0, 100);
        $msg = 'Agent désinstallé sur le poste le ' . date('d/m/Y à H:i') . ($who !== '' ? " (session : $who)" : '') . ' : il ne remonte plus rien.';
        foreach (rows('SELECT type FROM alerts WHERE agent_id = ? AND resolved_at IS NULL', [$aid]) as $al) alert_resolve($aid, (string)$al['type']);
        db_update('agents', ['offline_minutes' => 0, 'notes' => trim(((string)($agent['notes'] ?? '')) . "\n" . $msg)], 'id = ?', [$aid]);
        q("UPDATE tasks SET status = 'cancelled', done_at = ? WHERE agent_id = ? AND status IN ('pending','sent','unsigned')", [time(), $aid]);
        alert_raise($aid, 'uninstalled', $msg . ' Supprimez la fiche si c\'est voulu, sinon réinstallez l\'agent.', 'warning');
        db_insert('audit_log', ['ts' => time(), 'username' => 'agent', 'ip' => client_ip(), 'action' => 'agent.uninstalled_local', 'details' => (string)$agent['hostname'] . ($who !== '' ? " — session $who" : '')]);
        api_out(['ok' => true]);

    // -------------------------------------------------------------- résultat de tâche
    case 'task_result':
        $tid = (int)($data['task_id'] ?? 0);
        $t = row('SELECT * FROM tasks WHERE id = ? AND agent_id = ?', [$tid, $aid]);
        if (!$t) api_err('Tâche inconnue', 404);
        if (($data['status'] ?? '') === 'running') {
            db_update('tasks', ['status' => 'running', 'sent_at' => time()], "id = ? AND status IN ('pending','sent')", [$tid]);
            api_out(['ok' => true]);
        }
        $status = ($data['status'] ?? '') === 'success' ? 'success' : 'failed';
        if ($status === 'failed' && in_array($t['status'], ['cancelling', 'cancelled'], true)) $status = 'cancelled';
        $out = truncate_text(utf8_clean((string)($data['output'] ?? '')));
        $exit = isset($data['exit_code']) ? (int)$data['exit_code'] : null;
        db_update('tasks', ['status' => $status, 'exit_code' => $exit, 'output' => $out, 'done_at' => time()], 'id = ?', [$tid]);
        // agent désinstallé à la demande de la console : fiche retirée si demandé
        if ($t['type'] === 'uninstall_agent' && $status === 'success') {
            $pl = json_decode((string)$t['payload'], true) ?: [];
            if (!empty($pl['forget'])) {
                db_insert('audit_log', ['ts' => time(), 'username' => 'agent', 'ip' => client_ip(), 'action' => 'agent.uninstalled', 'details' => (string)$agent['hostname'] . ' (fiche retirée)']);
                delete_agent($aid);
                api_out(['ok' => true]);
            }
            db_update('agents', ['notes' => trim(((string)($agent['notes'] ?? '')) . "\nAgent désinstallé le " . date('d/m/Y H:i'))], 'id = ?', [$aid]);
        }
        // OU actualisée par le poste (gpupdate puis relecture immédiate)
        if ($t['type'] === 'refresh_ou' && $status === 'success') {
            $dn = substr(trim((string)($data['ad_dn'] ?? '')), 0, 512);
            if ($dn !== '' && strcasecmp($dn, (string)$agent['ad_dn']) !== 0) {
                db_update('agents', ['ad_dn' => $dn], 'id = ?', [$aid]);
                assign_ad_ou($aid, $dn, 'ad_dn');
                recompute_rule_groups();
            }
        }
        if ($t['type'] === 'uninstall_software' && $status === 'success') {
            $pl = json_decode((string)$t['payload'], true) ?: [];
            q('DELETE FROM software WHERE agent_id = ? AND name = ?', [$aid, (string)($pl['name'] ?? '')]);
        }
        if ($t['type'] === 'update' && $t['package_id']) {
            if ($status === 'success') { q('DELETE FROM package_updates WHERE agent_id = ? AND package_id = ?', [$aid, $t['package_id']]); recount_updates($aid); }
            else db_update('package_updates', ['last_error' => mb_substr($out, -2000)], 'agent_id = ? AND package_id = ?', [$aid, $t['package_id']]);
        }
        // installation interrompue par l'extinction du poste : reprogrammée automatiquement (une fois par tâche)
        $requeued = false;
        if ($exit === -5 && in_array($t['type'], ['package', 'update'], true) && !str_contains((string)$t['created_by'], '(relance)')) {
            db_insert('tasks', ['agent_id' => $aid, 'type' => $t['type'], 'package_id' => $t['package_id'], 'payload' => $t['payload'],
                'status' => 'pending', 'created_at' => time(), 'created_by' => mb_substr((string)$t['created_by'], 0, 80) . ' (relance)']);
            $requeued = true;
        }
        if ($t['type'] === 'package' && $t['package_id'] && !$requeued) {
            $payload = json_decode((string)$t['payload'], true) ?: [];
            record_package_result($aid, (int)$t['package_id'], ($payload['action'] ?? 'install') === 'uninstall' ? 'uninstall' : 'install',
                $status, $exit, $out);
        }
        api_out(['ok' => true]);

    // -------------------------------------------------------------- téléchargements
    case 'download':
        $p = row('SELECT * FROM packages WHERE id = ?', [(int)($data['package_id'] ?? 0)]);
        $path = $p && $p['file_name'] ? cfg('packages_dir') . '/' . $p['id'] . '/' . basename($p['file_name']) : '';
        if (!$path || !is_file($path)) api_err('Fichier introuvable', 404);
        send_file($path);

    case 'agent_download':
        $bin = agent_bin_path($agent);
        if (!is_file($bin)) api_err('Binaire introuvable', 404);
        send_file($bin);

    default:
        api_err('Action inconnue', 404);
}

function agent_bin_path(array $agent): string
{
    $os = $agent['platform'] === 'macos' ? 'darwin' : $agent['platform'];
    $arch = preg_replace('/[^a-z0-9]/', '', (string)$agent['arch']);
    return cfg('agent_dir') . '/vigie-agent-' . $os . '-' . $arch . ($os === 'windows' ? '.exe' : '');
}

function send_file(string $path): never
{
    while (ob_get_level()) ob_end_clean();
    // nginx sert lui-même le fichier (X-Accel-Redirect) : PHP est libéré immédiatement
    $data = realpath(cfg('data_dir'));
    $real = realpath($path);
    if (setting('x_accel', '0') === '1' && $data && $real && str_starts_with($real, $data . DIRECTORY_SEPARATOR)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('X-Accel-Redirect: /_openvigie_files/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($data) + 1)));
        exit;
    }
    // sans X-Accel (Apache) : envoi par PHP, avec reprise (Range) pour les agents dont le transfert a été coupé
    @set_time_limit(0);
    $size = (int)filesize($path);
    $from = 0;
    if (preg_match('/^bytes=(\d+)-$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m)) {
        $from = (int)$m[1];
        if ($from >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $from-" . ($size - 1) . "/$size");
    }
    header('Accept-Ranges: bytes');
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . ($size - $from));
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    $fh = fopen($path, 'rb');
    fseek($fh, $from);
    while (!feof($fh) && !connection_aborted()) { echo fread($fh, 1048576); flush(); }
    fclose($fh);
    exit;
}
