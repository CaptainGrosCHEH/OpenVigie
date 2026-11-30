<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Tâches périodiques — à lancer chaque minute :
//   * * * * * www-data php /var/www/openvigie/bin/cron.php >/dev/null 2>&1
if (PHP_SAPI !== 'cli') exit("CLI uniquement\n");
require dirname(__DIR__) . '/app/bootstrap.php';

if (maintenance_on()) exit(0); // migration de la base en cours

$lock = fopen(cfg('data_dir') . '/cron.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$now = time();

// 0. Commandes jamais signées : abandonnées au bout de 7 jours
q("UPDATE tasks SET status = 'cancelled', done_at = ?, output = 'Jamais signée' WHERE status = 'unsigned' AND created_at < ?", [$now, $now - COMMAND_VALIDITY]);
q("UPDATE sign_requests SET status = 'expired' WHERE status = 'waiting' AND created_at < ?", [$now - COMMAND_VALIDITY]);

// 0 bis. Compteurs de mises à jour recalculés une fois après la mise à jour 0.5.2 (périmètre « catalogue » par défaut)
if (setting('updates_recount', '') !== '0.5.2') { recount_updates(); setting_set('updates_recount', '0.5.2'); }

// 0 ter. Classement applications / composants des inventaires antérieurs à 0.5.3 (une fois)
if (setting('software_classified', '') !== '2') {
    $upd = db()->prepare('UPDATE software SET is_system = ? WHERE agent_id = ? AND name = ?');
    foreach (rows('SELECT s.agent_id, s.name, s.publisher, a.platform FROM software s JOIN agents a ON a.id = s.agent_id ') as $r) {
        $upd->execute([software_is_system($r['platform'], $r['name'], (string)$r['publisher']) ? 1 : 0, $r['agent_id'], $r['name']]);
    }
    setting_set('software_classified', '2');
}

// 1. Postes hors ligne (délai propre à chaque poste, sinon valeur par défaut des réglages)
foreach (rows('SELECT id, last_seen, offline_minutes, critical FROM agents WHERE last_seen IS NOT NULL') as $a) {
    $min = agent_offline_minutes($a);
    if ($min > 0 && (int)$a['last_seen'] < $now - $min * 60) {
        alert_raise((int)$a['id'], 'offline', 'Hors ligne depuis le ' . date('d/m/Y à H:i', (int)$a['last_seen']),
            (int)$a['critical'] === 1 ? 'critical' : 'warning');
    }
}

// 1 ter. Sauvegarde nocturne : absente depuis plus de 36 h (une fois la première sauvegarde faite)
$bs = backup_status();
if ($bs && !empty($bs['ok']) && (int)$bs['at'] < $now - 36 * 3600) {
    alert_raise(null, 'backup', 'Aucune sauvegarde du serveur depuis le ' . date('d/m/Y à H:i', (int)$bs['at']) . ' (tâche cron de sauvegarde arrêtée ?)', 'critical');
}

// 1 bis. Groupes dynamiques (règles)
recompute_rule_groups();

// 2. Tâches envoyées sans réponse depuis 3 h
q("UPDATE tasks SET status = 'timeout', done_at = ? WHERE status IN ('sent','running') AND sent_at < ?", [$now, $now - 10800]);
q("UPDATE tasks SET status = 'cancelled', done_at = ? WHERE status = 'cancelling' AND sent_at < ?", [$now, $now - 3 * 3600]);

// 2 bis. Agrégats horaires de supervision (historique long) — heures complètes non encore calculées
$hourNow = $now - ($now % 3600);
$from = (int)setting('rollup_until', 0);
if ($from === 0) {
    $min = val('SELECT MIN(ts) FROM metrics');
    $from = $min ? (int)$min - ((int)$min % 3600) : $hourNow;
}
for ($h = $from, $done = 0; $h < $hourNow && $done < 72; $h += 3600, $done++) {
    db_tx(function () use ($h) {
        q('DELETE FROM metrics_hourly WHERE ts = ?', [$h]);
        q('INSERT INTO metrics_hourly (agent_id, ts, samples, cpu_avg, cpu_max, mem_avg, mem_max, disk_max, rx_avg, rx_max, tx_avg, tx_max)
           SELECT agent_id, ?, COUNT(*), AVG(cpu), MAX(cpu), AVG(mem), MAX(mem), MAX(disk), AVG(net_rx), MAX(net_rx), AVG(net_tx), MAX(net_tx)
           FROM metrics WHERE ts >= ? AND ts < ? GROUP BY agent_id', [$h, $h, $h + 3600]);
    });
    setting_set('rollup_until', (string)($h + 3600));
}

// 3. Purge
q('DELETE FROM metrics WHERE ts < ?', [$now - 8 * 86400]);          // mesures brutes : 8 jours
q('DELETE FROM metrics_hourly WHERE ts < ?', [$now - 400 * 86400]); // agrégats horaires : 13 mois
foreach (glob(cfg('data_dir') . '/tmp/*') ?: [] as $f) {
    if (filemtime($f) < $now - 86400) @unlink($f); // envois abandonnés
}
q('DELETE FROM alerts WHERE resolved_at IS NOT NULL AND resolved_at < ?', [$now - 180 * 86400]);
q("DELETE FROM tasks WHERE status IN ('success','cancelled') AND done_at < ?", [$now - 180 * 86400]);
q('DELETE FROM audit_log WHERE ts < ?', [$now - 730 * 86400]);         // journal d'audit : 2 ans

// 4. Synchronisation AD
$every = (int)setting('ldap_sync_minutes', 60);
if ($every > 0 && ad_enabled() && (int)setting('ldap_last_sync', 0) < $now - $every * 60) {
    try {
        $s = ldap_sync();
        echo date('c') . " LDAP : " . json_encode($s) . "\n";
    } catch (Throwable $e) {
        setting_set('ldap_last_sync', (string)$now); // évite de boucler sur l'erreur
        alert_raise(null, 'ldap', 'Synchronisation AD en échec : ' . $e->getMessage());
        fwrite(STDERR, $e->getMessage() . "\n");
    }
}

// 5. Notifications en attente (e-mail, Teams, webhook)
try { notify_flush(); } catch (Throwable $e) { fwrite(STDERR, 'notifications : ' . $e->getMessage() . "\n"); }

flock($lock, LOCK_UN);
