<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// API JSON de l'explorateur de groupes (arborescence, membres, glisser-déposer, menus contextuels)
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function gj(array $d, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function g_kind(array $g): string
{
    if ($g['is_all']) return 'all';
    if ($g['source'] === 'ad_ou') return 'ou';
    if ($g['source'] === 'ad_group') return 'adgroup';
    return is_dynamic($g) ? 'dynamic' : 'manual';
}

function g_ids(): array
{
    return array_values(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))));
}

function g_local(int $gid): array
{
    $g = row('SELECT * FROM pc_groups WHERE id = ?', [$gid]);
    if (!$g || $g['is_all'] || $g['source'] !== 'local') gj(['error' => 'Opération possible uniquement sur un groupe local'], 400);
    return $g;
}

$act = (string)($_GET['act'] ?? $_POST['act'] ?? '');

// ---------------------------------------------------------------- lecture
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($act === 'tree') {
        $stats = group_stats();
        $nodes = [];
        foreach (rows('SELECT * FROM pc_groups ORDER BY name') as $g) {
            $s = $stats[$g['id']] ?? ['n' => 0, 'online' => 0, 'pkgs' => 0, 'failed' => 0];
            $nodes[] = ['id' => (int)$g['id'], 'name' => $g['name'], 'parent' => $g['parent_id'] ? (int)$g['parent_id'] : null,
                'kind' => g_kind($g), 'n' => $s['n'], 'online' => $s['online'], 'pkgs' => $s['pkgs'], 'failed' => $s['failed'],
                'desc' => (string)$g['description']];
        }
        $none = (int)val('SELECT COUNT(*) FROM agents WHERE id NOT IN (SELECT agent_id FROM group_members)');
        gj(['nodes' => $nodes, 'ungrouped' => $none, 'canEdit' => can('tech'), 'ad' => ad_enabled()]);
    }
    if ($act === 'members') {
        $gid = (string)($_GET['gid'] ?? '');
        $since = time() - online_seconds();
        $cols = 'a.id, a.hostname, a.platform, a.os_name, a.ip, a.logged_user, a.last_seen, a.rustdesk_id, a.cpu_pct, a.mem_pct, a.disk_pct, a.model, a.manufacturer';
        $src = [];
        if ($gid === 'none') {
            $list = rows("SELECT $cols FROM agents a WHERE a.id NOT IN (SELECT agent_id FROM group_members) ORDER BY a.hostname");
        } else {
            $g = row('SELECT * FROM pc_groups WHERE id = ?', [(int)$gid]);
            if (!$g) gj(['error' => 'Groupe introuvable'], 404);
            $ids = group_member_ids($g);
            $list = $ids ? rows("SELECT $cols FROM agents a WHERE a.id IN (" . in_ph($ids) . ') ORDER BY a.hostname', $ids) : [];
            foreach (rows('SELECT agent_id, source FROM group_members WHERE group_id = ?', [(int)$gid]) as $r) $src[(int)$r['agent_id']][] = $r['source'];
        }
        $out = [];
        foreach ($list as $a) {
            $s = $src[(int)$a['id']] ?? [];
            $out[] = ['id' => (int)$a['id'], 'host' => $a['hostname'], 'os' => $a['platform'], 'osname' => (string)$a['os_name'],
                'ip' => (string)$a['ip'], 'user' => (string)$a['logged_user'], 'online' => (int)$a['last_seen'] >= $since,
                'seen' => (int)$a['last_seen'], 'rd' => (bool)$a['rustdesk_id'], 'cpu' => $a['cpu_pct'], 'mem' => $a['mem_pct'], 'disk' => $a['disk_pct'],
                'model' => trim(($a['manufacturer'] ?? '') . ' ' . ($a['model'] ?? '')),
                'src' => $s ? array_values(array_unique($s)) : ($gid === 'none' ? [] : (!empty($g['is_all']) ? ['auto'] : ['sub'])),
                'manual' => in_array('manual', $s, true)];
        }
        gj(['members' => $out]);
    }
    gj(['error' => 'Action inconnue'], 404);
}

// ---------------------------------------------------------------- modifications
if (!can('tech')) gj(['error' => 'Droits insuffisants'], 403);

switch ($act) {
    case 'add':
        $to = (int)post('to');
        $g = row('SELECT * FROM pc_groups WHERE id = ?', [$to]);
        if (!$g || $g['is_all']) gj(['error' => 'Groupe cible invalide'], 400);
        foreach (g_ids() as $aid) group_add_member($to, $aid);
        audit('group.add_members', $g['name'] . ' : ' . count(g_ids()) . ' poste(s)');
        gj(['ok' => true, 'msg' => count(g_ids()) . ' poste(s) ajouté(s) à « ' . $g['name'] . ' »']);

    case 'move':
        $to = (int)post('to');
        $from = (int)post('from');
        $g = row('SELECT * FROM pc_groups WHERE id = ?', [$to]);
        if (!$g || $g['is_all']) gj(['error' => 'Groupe cible invalide'], 400);
        $moved = 0;
        foreach (g_ids() as $aid) {
            group_add_member($to, $aid);
            if ($from && $from !== $to) { group_remove_member($from, $aid, 'manual'); $moved++; }
        }
        audit('group.move_members', "#$from → " . $g['name'] . ' : ' . count(g_ids()) . ' poste(s)');
        gj(['ok' => true, 'msg' => count(g_ids()) . ' poste(s) ' . ($moved ? 'déplacé(s)' : 'ajouté(s)') . ' vers « ' . $g['name'] . ' »']);

    case 'remove':
        $gid = (int)post('gid');
        $n = 0;
        foreach (g_ids() as $aid) {
            if (val("SELECT 1 FROM group_members WHERE group_id = ? AND agent_id = ? AND source = 'manual'", [$gid, $aid])) {
                group_remove_member($gid, $aid, 'manual');
                $n++;
            }
        }
        audit('group.remove_members', "#$gid : $n poste(s)");
        gj(['ok' => true, 'msg' => $n ? "$n poste(s) retiré(s) du groupe" : 'Aucun poste retiré (appartenance automatique : règle ou AD)']);

    case 'create':
        $name = trim(post('name'));
        if ($name === '') gj(['error' => 'Nom requis'], 400);
        $parent = (int)post('parent');
        if ($parent) g_local($parent);
        $id = db_insert('pc_groups', ['name' => mb_substr($name, 0, 255), 'description' => '', 'source' => 'local', 'is_all' => 0,
            'created_at' => time(), 'rules_match' => 'all', 'parent_id' => $parent ?: null]);
        audit('group.create', $name);
        gj(['ok' => true, 'id' => $id, 'msg' => 'Groupe « ' . $name . ' » créé']);

    case 'rename':
        $g = row('SELECT * FROM pc_groups WHERE id = ?', [(int)post('gid')]);
        $name = trim(post('name'));
        if (!$g || $g['is_all'] || $name === '') gj(['error' => 'Renommage impossible'], 400);
        db_update('pc_groups', ['name' => mb_substr($name, 0, 255)], 'id = ?', [$g['id']]);
        audit('group.rename', $g['name'] . ' → ' . $name);
        gj(['ok' => true, 'msg' => 'Groupe renommé']);

    case 'reparent':
        $g = g_local((int)post('gid'));
        $parent = (int)post('parent');
        if ($parent) {
            g_local($parent);
            if ($parent === (int)$g['id'] || in_array($parent, group_descendants((int)$g['id']), true)) {
                gj(['error' => 'Un groupe ne peut pas être placé dans lui-même ou dans un de ses sous-groupes'], 400);
            }
        }
        db_update('pc_groups', ['parent_id' => $parent ?: null], 'id = ?', [$g['id']]);
        audit('group.reparent', $g['name'] . ' → #' . $parent);
        gj(['ok' => true, 'msg' => '« ' . $g['name'] . ' » déplacé']);

    case 'delete':
        $g = row('SELECT * FROM pc_groups WHERE id = ?', [(int)post('gid')]);
        if (!$g || $g['is_all']) gj(['error' => 'Suppression impossible'], 400);
        group_delete((int)$g['id']);
        audit('group.delete', $g['name']);
        gj(['ok' => true, 'msg' => 'Groupe « ' . $g['name'] . ' » supprimé (ses sous-groupes remontent d\'un niveau)']);

    case 'task':
        $type = post('type');
        if (!in_array($type, ['inventory', 'reboot', 'shutdown', 'logs'], true)) gj(['error' => 'Action inconnue'], 400);
        $ids = g_ids();
        foreach ($ids as $aid) create_task($aid, $type);
        audit('agents.' . $type, count($ids) . ' poste(s) depuis l\'explorateur');
        gj(['ok' => true, 'msg' => TASK_TYPES[$type] . ' programmé(e) sur ' . count($ids) . ' poste(s)',
            'sign' => !empty($GLOBALS['sign_needed']) ? url('sign', ['next' => url('groups')]) : null]);
}
gj(['error' => 'Action inconnue'], 404);
