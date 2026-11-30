<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
function alert_raise(?int $agentId, string $type, string $message, string $level = 'warning'): void
{
    $open = val(
        'SELECT id FROM alerts WHERE ' . ($agentId === null ? 'agent_id IS NULL' : 'agent_id = ?') .
        ' AND type = ? AND resolved_at IS NULL',
        $agentId === null ? [$type] : [$agentId, $type]
    );
    if ($open) {
        $prev = (string)val('SELECT level FROM alerts WHERE id = ?', [$open]);
        db_update('alerts', ['message' => $message, 'level' => $level], 'id = ?', [$open]);
        // aggravation (avertissement → critique) : nouvelle notification
        if ($prev !== 'critical' && $level === 'critical') alert_notify($agentId, $type, $message, $level);
        return;
    }
    db_insert('alerts', [
        'agent_id' => $agentId, 'type' => $type, 'level' => $level,
        'message' => $message, 'created_at' => time(),
    ]);
    alert_notify($agentId, $type, $message, $level);
}

function alert_notify(?int $agentId, string $type, string $message, string $level): void
{
    $host = $agentId ? (string)val('SELECT hostname FROM agents WHERE id = ?', [$agentId]) : '';
    $title = ($host !== '' ? "$host : " : 'Serveur : ') . alert_type_label($type);
    notify_queue(notify_event_of($type, $level), $level, $agentId, $type, $title, $message);
}

function alert_type_label(string $type): string
{
    if (str_starts_with($type, 'deploy_')) return 'échec de déploiement';
    if (str_starts_with($type, 'svc_')) return 'service arrêté';
    return [
        'offline' => 'hors ligne', 'disk' => 'disque plein', 'backup' => 'sauvegarde', 'ldap' => 'synchronisation AD',
        'reenroll' => 'poste réenrôlé', 'uninstalled' => 'agent désinstallé',
    ][$type] ?? $type;
}

function alert_resolve(?int $agentId, string $type): void
{
    $where = ($agentId === null ? 'agent_id IS NULL' : 'agent_id = ?') . ' AND type = ? AND resolved_at IS NULL';
    $n = db_update('alerts', ['resolved_at' => time()], $where, $agentId === null ? [$type] : [$agentId, $type]);
    // résolution notifiée seulement si l'alerte l'avait été
    if ($n > 0 && setting('webhook_resolved', '1') === '1'
        && val("SELECT 1 FROM notify_queue WHERE alert_key = ? AND event <> 'resolved' ORDER BY id DESC LIMIT 1", [($agentId ?? 0) . ':' . $type])) {
        $host = $agentId ? (string)val('SELECT hostname FROM agents WHERE id = ?', [$agentId]) : 'Serveur';
        notify_queue('resolved', 'ok', $agentId, $type, "$host : " . alert_type_label($type) . ' — résolu', 'L\'alerte est terminée.');
    }
}
