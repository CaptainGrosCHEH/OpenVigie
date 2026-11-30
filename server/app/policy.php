<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Politique de déploiement : état souhaité des logiciels selon les groupes du poste

const DETECT_TYPES = [
    'none'     => 'Aucune (se fier au dernier résultat)',
    'file'     => 'Fichier / dossier présent',
    'registry' => 'Clé de registre présente (Windows)',
    'software' => 'Nom dans la liste des logiciels installés',
    'command'  => 'Commande (code retour 0 = installé)',
];

const MAX_ATTEMPTS = 3;

/** Paquets souhaités pour un poste. En cas de conflit entre groupes, « install » l'emporte. */
function desired_packages(array $agent): array
{
    $gids = agent_group_ids((int)$agent['id']);
    if (!$gids) return [];
    $list = rows(
        'SELECT gp.action, gp.group_id, gp.timing, p.* FROM group_packages gp
         JOIN packages p ON p.id = gp.package_id
         WHERE gp.group_id IN (' . in_ph($gids) . ') AND p.platform = ?
         ORDER BY p.name',
        array_merge($gids, [$agent['platform']])
    );
    $out = [];
    foreach ($list as $r) {
        $id = (int)$r['id'];
        $r['timing'] = deploy_timing($r['timing'] ?? null);
        if (isset($out[$id])) {
            if ($r['action'] === 'install') $out[$id]['action'] = 'install';
            // plusieurs groupes : « immédiatement » l'emporte
            if ($r['timing'] === 'immediate') $out[$id]['timing'] = 'immediate';
            $out[$id]['via'][] = (int)$r['group_id'];
            continue;
        }
        $r['via'] = [(int)$r['group_id']];
        $out[$id] = $r;
    }
    // exceptions propres au poste : un logiciel désinstallé de ce poste n'y est plus réinstallé par son groupe
    foreach (rows('SELECT package_id FROM package_exclusions WHERE agent_id = ?', [(int)$agent['id']]) as $x) {
        if (isset($out[(int)$x['package_id']]) && $out[(int)$x['package_id']]['action'] === 'install') unset($out[(int)$x['package_id']]);
    }
    return array_values($out);
}

function package_states(int $agentId): array
{
    $s = [];
    foreach (rows('SELECT * FROM package_state WHERE agent_id = ?', [$agentId]) as $r) $s[(int)$r['package_id']] = $r;
    return $s;
}

function package_for_agent(array $p): array
{
    return [
        'id' => (int)$p['id'],
        'name' => $p['name'],
        'version' => (string)$p['version'],
        'has_file' => !empty($p['file_name']),
        'file_name' => (string)$p['file_name'],
        'sha256' => (string)$p['file_sha256'],
        'size' => (int)$p['file_size'],
        'install_cmd' => (string)$p['install_cmd'],
        'uninstall_cmd' => (string)$p['uninstall_cmd'],
        'detect_type' => (string)$p['detect_type'],
        'detect_value' => (string)$p['detect_value'],
        'kind' => (string)($p['kind'] ?? 'custom'),
        'shell' => ($p['kind'] ?? '') === 'script' ? (string)$p['ref'] : '',
    ] + package_update_fields($p) + (
        // manifeste signé : l'agent en mode signé n'utilise que ce qu'il contient
        !empty($p['manifest_sig']) && (string)$p['manifest_blob'] === package_blob($p)
            ? ['manifest' => (string)$p['manifest_blob'], 'sig' => (string)$p['manifest_sig']] : []);
}

const DEPLOY_TIMINGS = ['immediate' => 'Immédiatement', 'shutdown' => 'À l\'arrêt du poste'];

function deploy_timing_default(): string
{
    return setting('deploy_timing', 'immediate') === 'shutdown' ? 'shutdown' : 'immediate';
}

/** Moment d'installation effectif d'une affectation (NULL = réglage par défaut) */
function deploy_timing(?string $t): string
{
    return isset(DEPLOY_TIMINGS[(string)$t]) ? (string)$t : deploy_timing_default();
}

/** Affecte (ou met à jour) un logiciel à un groupe */
function assign_package(int $gid, int $pid, string $action, ?string $timing = null): void
{
    $action = $action === 'uninstall' ? 'uninstall' : 'install';
    $timing = isset(DEPLOY_TIMINGS[(string)$timing]) ? $timing : null;
    if (db_update('group_packages', ['action' => $action, 'timing' => $timing], 'group_id = ? AND package_id = ?', [$gid, $pid]) === 0
        && !val('SELECT 1 FROM group_packages WHERE group_id = ? AND package_id = ?', [$gid, $pid])) {
        db_insert('group_packages', ['group_id' => $gid, 'package_id' => $pid, 'action' => $action, 'timing' => $timing]);
    }
}

/** Liste de choix « Quand » pour les formulaires d'affectation */
function timing_select(string $cur = '', string $cls = 'w100'): string
{
    $h = '<select name="timing" class="' . $cls . '"><option value="">Par défaut (' . h(mb_strtolower(DEPLOY_TIMINGS[deploy_timing_default()])) . ')</option>';
    foreach (DEPLOY_TIMINGS as $v => $l) $h .= '<option value="' . $v . '"' . ($cur === $v ? ' selected' : '') . '>' . h($l) . '</option>';
    return $h . '</select>';
}

function timing_badge(?string $t): string
{
    $eff = deploy_timing($t);
    return $eff === 'shutdown' ? '<span class="badge info" title="Installation à l\'arrêt du poste' . ($t ? '' : ' (réglage par défaut)') . '">⏻ À l\'arrêt</span>' : '';
}

/** Politique transmise à l'agent (les paquets bloqués après N échecs sont exclus) */
function policy_for_agent(array $agent): array
{
    $states = package_states((int)$agent['id']);
    $items = [];
    foreach (desired_packages($agent) as $p) {
        $st = $states[(int)$p['id']] ?? null;
        if ($st && $st['status'] === 'failed' && (int)$st['attempts'] >= MAX_ATTEMPTS && $st['action'] === $p['action']) {
            continue;
        }
        $item = package_for_agent($p);
        $item['action'] = $p['action'];
        $item['timing'] = $p['timing'];
        $item['state'] = $st && $st['action'] === $p['action'] ? $st['status'] : '';
        $items[] = $item;
    }
    return $items;
}

function policy_hash(array $agent): string
{
    $items = policy_for_agent($agent);
    // l'état n'entre dans l'empreinte que pour les détections « none »
    foreach ($items as &$i) if ($i['detect_type'] !== 'none') unset($i['state']);
    return md5(json_encode($items));
}

/** Enregistre le résultat d'une opération de paquet (politique ou tâche manuelle) */
function record_package_result(int $agentId, int $packageId, string $action, string $result, ?int $exitCode, string $output): void
{
    $st = row('SELECT * FROM package_state WHERE agent_id = ? AND package_id = ?', [$agentId, $packageId]);
    $okStatus = $action === 'install' ? 'installed' : 'absent';
    if ($result === 'scheduled') {
        // reporté à l'arrêt du poste : ni succès ni échec
        $data = ['status' => 'scheduled', 'action' => $action, 'attempts' => $st && $st['action'] === $action ? (int)$st['attempts'] : 0,
                 'updated_at' => time(), 'message' => 'Prévu à l\'arrêt du poste'];
    } elseif ($result === 'interrupted') {
        // installation coupée par l'extinction du poste : relancée sans compter comme un échec
        $data = ['status' => 'pending', 'action' => $action, 'attempts' => $st && $st['action'] === $action ? (int)$st['attempts'] : 0,
                 'updated_at' => time(), 'message' => mb_substr(utf8_clean($output), -500)];
    } elseif ($result === 'compliant' || $result === 'success') {
        $data = ['status' => $okStatus, 'action' => $action, 'attempts' => 0, 'updated_at' => time(),
                 'message' => $result === 'compliant' ? 'Déjà conforme' : 'OK (code ' . (int)$exitCode . ')'];
        alert_resolve($agentId, 'deploy_' . $packageId);
    } else {
        $attempts = ($st && $st['action'] === $action && $st['status'] === 'failed') ? (int)$st['attempts'] + 1 : 1;
        $data = ['status' => 'failed', 'action' => $action, 'attempts' => $attempts, 'updated_at' => time(),
                 'message' => mb_substr(utf8_clean($output), -500)];
        if ($attempts >= MAX_ATTEMPTS) {
            $name = (string)val('SELECT name FROM packages WHERE id = ?', [$packageId]);
            alert_raise($agentId, 'deploy_' . $packageId,
                "Échec du déploiement de « $name » ($action) après $attempts tentatives", 'warning');
        }
    }
    if ($st) {
        if ($result === 'compliant' && $st['status'] === $okStatus && $st['action'] === $action) return;
        db_update('package_state', $data, 'agent_id = ? AND package_id = ?', [$agentId, $packageId]);
    } else {
        db_insert('package_state', $data + ['agent_id' => $agentId, 'package_id' => $packageId]);
    }
}
