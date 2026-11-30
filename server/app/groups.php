<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Groupes de postes : locaux, OU Active Directory, groupes de sécurité AD

const GROUP_SOURCES = [
    'local'    => 'Local',
    'ad_ou'    => 'OU AD',
    'ad_group' => 'Groupe AD',
];

const MEMBER_SOURCES = [
    'manual' => 'Manuel',
    'rule'   => 'Règle automatique',
    'sub'    => 'Via un sous-groupe',
    'ad_dn'  => 'AD (remonté par l\'agent)',
    'ldap'   => 'AD (synchro LDAP)',
];

/** Arborescence des groupes : parent de chaque groupe (cache par requête) */
function group_parents(bool $reload = false): array
{
    static $map = null;
    if ($map === null || $reload) {
        $map = [];
        foreach (rows('SELECT id, parent_id FROM pc_groups') as $r) $map[(int)$r['id']] = $r['parent_id'] ? (int)$r['parent_id'] : null;
    }
    return $map;
}

function group_ancestors(int $gid): array
{
    $p = group_parents();
    $out = [];
    $seen = [$gid => true];
    while (($gid = $p[$gid] ?? null) !== null && !isset($seen[$gid])) { $out[] = $gid; $seen[$gid] = true; }
    return $out;
}

function group_descendants(int $gid): array
{
    $children = [];
    foreach (group_parents() as $id => $parent) if ($parent !== null) $children[$parent][] = $id;
    $out = [];
    $stack = [$gid];
    while ($stack) {
        foreach ($children[array_pop($stack)] ?? [] as $c) if (!in_array($c, $out, true)) { $out[] = $c; $stack[] = $c; }
    }
    return $out;
}

/** Identifiants des groupes d'un poste : directs, groupes parents (héritage) et « Tous les postes » */
function agent_group_ids(int $agentId): array
{
    $ids = array_map('intval', array_column(
        rows('SELECT DISTINCT group_id FROM group_members WHERE agent_id = ?', [$agentId]), 'group_id'));
    foreach ($ids as $g) foreach (group_ancestors($g) as $a) $ids[] = $a;
    foreach (rows('SELECT id FROM pc_groups WHERE is_all = 1') as $r) $ids[] = (int)$r['id'];
    return array_values(array_unique($ids));
}

function agent_groups(int $agentId): array
{
    $out = [];
    foreach (rows('SELECT * FROM pc_groups WHERE is_all = 1') as $g) {
        $g['sources'] = ['auto'];
        $out[$g['id']] = $g;
    }
    foreach (rows('SELECT g.*, m.source msrc FROM group_members m JOIN pc_groups g ON g.id = m.group_id
                   WHERE m.agent_id = ? ORDER BY g.name', [$agentId]) as $g) {
        if (!isset($out[$g['id']])) {
            $g['sources'] = [];
            $out[$g['id']] = $g;
        }
        $out[$g['id']]['sources'][] = $g['msrc'];
    }
    return array_values($out);
}

/** Postes d'un groupe, y compris ceux de ses sous-groupes */
function group_member_ids(array $g): array
{
    if (!empty($g['is_all'])) return array_map('intval', array_column(rows('SELECT id FROM agents'), 'id'));
    $gids = array_merge([(int)$g['id']], group_descendants((int)$g['id']));
    return array_map('intval', array_column(
        rows('SELECT DISTINCT agent_id FROM group_members WHERE group_id IN (' . in_ph($gids) . ')', $gids), 'agent_id'));
}

function group_add_member(int $gid, int $aid, string $source = 'manual'): void
{
    if (!val('SELECT 1 FROM group_members WHERE group_id = ? AND agent_id = ? AND source = ?', [$gid, $aid, $source])) {
        db_insert('group_members', ['group_id' => $gid, 'agent_id' => $aid, 'source' => $source]);
    }
}

function group_remove_member(int $gid, int $aid, ?string $source = 'manual'): void
{
    if ($source === null) q('DELETE FROM group_members WHERE group_id = ? AND agent_id = ?', [$gid, $aid]);
    else q('DELETE FROM group_members WHERE group_id = ? AND agent_id = ? AND source = ?', [$gid, $aid, $source]);
}

function group_delete(int $gid): void
{
    db_tx(function () use ($gid) {
        q('DELETE FROM group_members WHERE group_id = ?', [$gid]);
        q('DELETE FROM group_packages WHERE group_id = ?', [$gid]);
        $parent = val('SELECT parent_id FROM pc_groups WHERE id = ?', [$gid]);
        q('UPDATE pc_groups SET parent_id = ? WHERE parent_id = ?', [$parent ?: null, $gid]); // les sous-groupes remontent d'un niveau
        q('DELETE FROM pc_groups WHERE id = ? AND is_all = 0', [$gid]);
    });
}

// ---- Distinguished Names ------------------------------------------------

/** Découpe un DN en RDN en respectant les virgules échappées */
function dn_split(string $dn): array
{
    $parts = preg_split('/(?<!\\\\),/', trim($dn));
    return array_values(array_filter(array_map('trim', $parts), fn($p) => $p !== ''));
}

function rdn_value(string $rdn): string
{
    $v = substr($rdn, strpos($rdn, '=') + 1);
    return str_replace(['\\,', '\\+', '\\"', '\\\\'], [',', '+', '"', '\\'], $v);
}

function rdn_type(string $rdn): string
{
    return strtoupper(trim(substr($rdn, 0, (int)strpos($rdn, '='))));
}

/** « OU=Compta,OU=Paris,DC=corp,DC=local » → « corp.local/Paris/Compta » */
function dn_to_label(string $dn): string
{
    $dc = [];
    $path = [];
    foreach (dn_split($dn) as $rdn) {
        if (rdn_type($rdn) === 'DC') $dc[] = rdn_value($rdn);
        else $path[] = rdn_value($rdn);
    }
    return implode('.', $dc) . ($path ? '/' . implode('/', array_reverse($path)) : '');
}

/**
 * Conteneurs (OU / CN) d'un objet ordinateur, du plus proche au plus haut.
 * Avec $inherit, on remonte jusqu'à la racine du domaine (comme les GPO).
 */
function ou_chain(string $objectDn, bool $inherit): array
{
    $parts = dn_split($objectDn);
    array_shift($parts); // retire CN=PC01
    $chain = [];
    while ($parts && rdn_type($parts[0]) !== 'DC') {
        $chain[] = implode(',', $parts);
        if (!$inherit) break;
        array_shift($parts);
    }
    return $chain;
}

function ensure_ad_group(string $source, string $dn, ?string $label = null): int
{
    $id = val('SELECT id FROM pc_groups WHERE source = ? AND lower(ad_dn) = lower(?)', [$source, $dn]);
    if ($id) return (int)$id;
    if ($label === null) {
        $label = $source === 'ad_ou' ? dn_to_label($dn) : 'AD : ' . rdn_value(dn_split($dn)[0] ?? $dn);
    }
    return db_insert('pc_groups', [
        'name' => $label,
        'description' => ($source === 'ad_ou' ? 'Unité d\'organisation ' : 'Groupe de sécurité ') . $dn,
        'source' => $source, 'ad_dn' => $dn, 'is_all' => 0, 'created_at' => time(),
    ]);
}

/** Rattache un poste aux groupes d'OU correspondant à son DN */
function assign_ad_ou(int $agentId, string $computerDn, string $memberSource): array
{
    $inherit = setting('ad_inherit', '1') === '1';
    $gids = [];
    foreach (ou_chain($computerDn, $inherit) as $ouDn) {
        $gids[] = ensure_ad_group('ad_ou', $ouDn);
    }
    // on remplace les appartenances OU de cette source
    $current = array_map('intval', array_column(rows(
        "SELECT m.group_id FROM group_members m JOIN pc_groups g ON g.id = m.group_id
         WHERE m.agent_id = ? AND m.source = ? AND g.source = 'ad_ou'", [$agentId, $memberSource]), 'group_id'));
    foreach (array_diff($current, $gids) as $gid) group_remove_member($gid, $agentId, $memberSource);
    foreach (array_diff($gids, $current) as $gid) group_add_member($gid, $agentId, $memberSource);
    return $gids;
}

// ---- Groupes dynamiques : appartenance calculée par règles ---------------------------

/** Colonnes nécessaires à l'évaluation des règles (jamais l'inventaire JSON complet) */
const AGENT_RULE_COLUMNS = 'SELECT id, hostname, platform, os_name, os_version, ip, ad_dn, logged_user, manufacturer, model FROM agents';

const RULE_FIELDS = [
    'platform' => ['Système', 'est'],
    'hostname' => ['Nom du poste', 'correspond à'],
    'ip'       => ['Adresse IP', 'dans le réseau'],
    'ou'       => ['Unité d\'organisation AD', 'est dans'],
    'os_name'  => ['Version du système', 'contient'],
    'model'    => ['Fabricant / modèle', 'contient'],
    'software' => ['Logiciel installé', 'contient'],
    'user'     => ['Utilisateur connecté', 'contient'],
];

const RULE_HELP = [
    'platform' => 'windows, linux ou macos',
    'hostname' => 'jokers * et ? ; plusieurs valeurs séparées par des virgules — ex. PC-COMPTA-*, PORT-*',
    'ip'       => 'réseau CIDR ou début d\'adresse — ex. 192.168.10.0/24, 10.1.',
    'ou'       => 'OU et toutes ses sous-OU',
    'os_name'  => 'ex. Windows 11, Ubuntu 24.04',
    'model'    => 'ex. Dell, Latitude 5440, VMware',
    'software' => 'ex. AutoCAD, Office',
    'user'     => 'ex. dupont',
];

function group_rules(array $g): array
{
    $r = json_decode((string)($g['rules'] ?? ''), true);
    return is_array($r) ? array_values(array_filter($r, fn($x) => isset(RULE_FIELDS[$x['field'] ?? '']) && trim((string)($x['value'] ?? '')) !== '')) : [];
}

function is_dynamic(array $g): bool
{
    return !empty(group_rules($g));
}

function ip_in(string $ip, string $spec): bool
{
    $spec = trim($spec);
    if ($spec === '' || $ip === '') return false;
    if (str_contains($spec, '/')) {
        [$net, $bits] = explode('/', $spec, 2);
        $ipl = ip2long($ip);
        $netl = ip2long(trim($net));
        $bits = (int)$bits;
        if ($ipl === false || $netl === false || $bits < 0 || $bits > 32) return false;
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        return ($ipl & $mask) === ($netl & $mask);
    }
    return str_starts_with($ip, $spec);
}

function wildcard_match(string $pattern, string $value): bool
{
    $re = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote(strtolower(trim($pattern)), '/')) . '$/';
    return (bool)preg_match($re, strtolower($value));
}

/** Teste une règle sur un poste ($ctx : données préchargées) */
function rule_matches(array $rule, array $a, array $ctx): bool
{
    $v = trim((string)$rule['value']);
    $values = array_filter(array_map('trim', explode(',', $v)), 'strlen');
    $ok = false;
    switch ($rule['field']) {
        case 'platform':
            $ok = in_array($a['platform'], array_map('strtolower', $values), true);
            break;
        case 'hostname':
            foreach ($values as $p) if (wildcard_match($p, (string)$a['hostname'])) { $ok = true; break; }
            break;
        case 'ip':
            foreach ($values as $p) if (ip_in((string)$a['ip'], $p)) { $ok = true; break; }
            break;
        case 'ou':
            $dn = strtolower((string)$a['ad_dn']);
            $ou = strtolower($v);
            $ok = $dn !== '' && (str_ends_with($dn, ',' . $ou) || $dn === $ou);
            break;
        case 'os_name':
            foreach ($values as $p) if (stripos(($a['os_name'] ?? '') . ' ' . ($a['os_version'] ?? ''), $p) !== false) { $ok = true; break; }
            break;
        case 'model':
            $hw = ($a['manufacturer'] ?? '') . ' ' . ($a['model'] ?? '');
            foreach ($values as $p) if (stripos($hw, $p) !== false) { $ok = true; break; }
            break;
        case 'software':
            foreach ($values as $p) if (isset($ctx['sw'][strtolower($p)][$a['id']])) { $ok = true; break; }
            break;
        case 'user':
            foreach ($values as $p) if (stripos((string)$a['logged_user'], $p) !== false) { $ok = true; break; }
            break;
    }
    return !empty($rule['not']) ? !$ok : $ok;
}

/** Postes correspondant aux règles d'un groupe */
function rule_matching_agents(array $rules, string $match = 'all', ?array $agents = null): array
{
    if (!$rules) return [];
    $agents ??= rows(AGENT_RULE_COLUMNS);
    $ctx = ['sw' => []];
    foreach ($rules as $r) {
        if ($r['field'] === 'software') {
            foreach (array_filter(array_map('trim', explode(',', (string)$r['value'])), 'strlen') as $p) {
                $ctx['sw'][strtolower($p)] = array_flip(array_map('intval', array_column(
                    rows('SELECT DISTINCT agent_id FROM software WHERE lower(name) LIKE ?', ['%' . strtolower($p) . '%']), 'agent_id')));
            }
        }
    }
    $out = [];
    foreach ($agents as $a) {
        $hits = 0;
        foreach ($rules as $r) if (rule_matches($r, $a, $ctx)) $hits++;
        if ($match === 'any' ? $hits > 0 : $hits === count($rules)) $out[] = (int)$a['id'];
    }
    return $out;
}

/** Recalcule l'appartenance des groupes dynamiques (tous, ou un seul) */
function recompute_rule_groups(?int $onlyGroup = null): int
{
    $groups = $onlyGroup ? rows('SELECT * FROM pc_groups WHERE id = ?', [$onlyGroup])
        : rows("SELECT * FROM pc_groups WHERE (rules IS NOT NULL AND rules <> '') OR id IN (SELECT DISTINCT group_id FROM group_members WHERE source = 'rule')");
    $agents = null;
    $changes = 0;
    foreach ($groups as $g) {
        $rules = group_rules($g);
        if ($rules && $agents === null) {
            $agents = rows(AGENT_RULE_COLUMNS);
        }
        $want = $rules ? rule_matching_agents($rules, (string)($g['rules_match'] ?: 'all'), $agents) : [];
        $have = array_map('intval', array_column(rows("SELECT agent_id FROM group_members WHERE group_id = ? AND source = 'rule'", [$g['id']]), 'agent_id'));
        foreach (array_diff($want, $have) as $aid) { group_add_member((int)$g['id'], $aid, 'rule'); $changes++; }
        foreach (array_diff($have, $want) as $aid) { group_remove_member((int)$g['id'], $aid, 'rule'); $changes++; }
    }
    return $changes;
}

/** Statistiques de tous les groupes (sous-groupes inclus) : postes, en ligne, logiciels, conformité */
function group_stats(): array
{
    $since = time() - online_seconds();
    $agents = [];
    foreach (rows('SELECT id, platform, last_seen FROM agents') as $a) {
        $agents[(int)$a['id']] = [$a['platform'], (int)$a['last_seen'] >= $since];
    }
    $direct = [];
    foreach (rows('SELECT DISTINCT group_id, agent_id FROM group_members') as $r) $direct[(int)$r['group_id']][(int)$r['agent_id']] = true;
    $groups = rows('SELECT id, is_all FROM pc_groups');
    $pkgs = [];
    foreach (rows('SELECT gp.group_id, gp.package_id, gp.action, p.platform FROM group_packages gp JOIN packages p ON p.id = gp.package_id') as $r) {
        $pkgs[(int)$r['group_id']][] = $r;
    }
    // états de déploiement indexés (agent, paquet)
    $state = [];
    foreach (rows('SELECT agent_id, package_id, status, action FROM package_state') as $r) {
        $state[(int)$r['agent_id'] . ':' . (int)$r['package_id']] = $r;
    }
    $st = [];
    foreach ($groups as $g) {
        $gid = (int)$g['id'];
        if ($g['is_all']) {
            $members = array_keys($agents);
        } else {
            $members = [];
            foreach (array_merge([$gid], group_descendants($gid)) as $sub) $members += $direct[$sub] ?? [];
            $members = array_keys($members);
        }
        $online = 0;
        foreach ($members as $aid) if (!empty($agents[$aid][1])) $online++;
        $t = $ok = $ko = 0;
        foreach ($pkgs[$gid] ?? [] as $p) {
            foreach ($members as $aid) {
                if (($agents[$aid][0] ?? '') !== $p['platform']) continue;
                $t++;
                $s = $state[$aid . ':' . $p['package_id']] ?? null;
                if ($s && $s['action'] === $p['action']) { if ($s['status'] === 'failed') $ko++; else $ok++; }
            }
        }
        $st[$gid] = ['n' => count($members), 'online' => $online, 'pkgs' => count($pkgs[$gid] ?? []), 'targets' => $t, 'ok' => $ok, 'failed' => $ko];
    }
    return $st;
}
