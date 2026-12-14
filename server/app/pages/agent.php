<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
$id = (int)($_GET['id'] ?? 0);
$a = row('SELECT * FROM agents WHERE id = ?', [$id]);
if (!$a) { flash('Poste introuvable.', 'err'); redirect(url('agents')); }
$self = url('agent', ['id' => $id]);

// ---- actions --------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('act');
    require_role(in_array($act, ['delete', 'uninstall_agent'], true) ? 'admin' : 'tech');
    $tab = '';
    switch ($act) {
        case 'inventory': case 'reboot': case 'shutdown': case 'logs':
            create_task($id, $act);
            flash('Tâche « ' . TASK_TYPES[$act] . ' » programmée — exécution au prochain contact de l\'agent'
                . ($act === 'logs' ? ' ; le journal apparaîtra dans l\'onglet Tâches (bouton « Sortie »).' : '.'));
            $tab = '#tasks';
            break;
        case 'refresh_ou':
            if ($a['platform'] === 'windows') {
                create_task($id, 'refresh_ou');
                flash('Actualisation de l\'OU demandée : le poste réapplique ses stratégies de groupe (gpupdate) et remonte son emplacement AD'
                    . (is_online($a) ? ' — résultat dans une à deux minutes.' : ' dès qu\'il sera en ligne.'));
            } elseif (ad_enabled()) {
                try {
                    $r = ldap_sync();
                    flash('Synchronisation Active Directory effectuée (' . h(json_encode($r, JSON_UNESCAPED_UNICODE)) . ').');
                } catch (Throwable $e) { flash('Synchronisation AD en échec : ' . $e->getMessage(), 'err'); }
            }
            break;
        case 'critical':
            db_update('agents', ['critical' => post('on') === '1' ? 1 : 0], 'id = ?', [$id]);
            audit('agent.critical', $a['hostname'] . ' → ' . (post('on') === '1' ? 'oui' : 'non'));
            flash(post('on') === '1' ? 'Poste marqué critique : son passage hors ligne est une alerte critique, notifiée selon les réglages.' : 'Poste non critique.');
            break;
        case 'script':
            $shell = post('shell');
            if (trim((string)$_POST['script']) === '') { flash('Script vide.', 'err'); break; }
            create_task($id, 'script', ['shell' => $shell, 'script' => (string)$_POST['script'], 'timeout' => (int)post('timeout', '600')]);
            flash('Script programmé.');
            $tab = '#tasks';
            break;
        case 'package':
            $pkg = row('SELECT * FROM packages WHERE id = ? AND platform = ?', [(int)post('package_id'), $a['platform']]);
            if ($pkg) {
                $action = post('action') === 'uninstall' ? 'uninstall' : 'install';
                create_task($id, 'package', ['action' => $action], (int)$pkg['id']);
                flash(($action === 'install' ? 'Installation' : 'Désinstallation') . ' de ' . $pkg['name'] . ' programmée.');
            }
            $tab = '#tasks';
            break;
        case 'pkg_remove':
            // désinstallation d'un logiciel du catalogue sur ce poste ; s'il est déployé par un groupe, le poste en est exclu
            $pkg = row('SELECT * FROM packages WHERE id = ? AND platform = ?', [(int)post('package_id'), $a['platform']]);
            if ($pkg) {
                if (post('exclude') === '1' && !val('SELECT 1 FROM package_exclusions WHERE agent_id = ? AND package_id = ?', [$id, $pkg['id']])) {
                    db_insert('package_exclusions', ['agent_id' => $id, 'package_id' => $pkg['id'], 'created_at' => time(), 'created_by' => current_user()['username']]);
                }
                create_task($id, 'package', ['action' => 'uninstall'], (int)$pkg['id']);
                audit('package.remove_one', $pkg['name'] . ' sur ' . $a['hostname']);
                flash('Désinstallation de ' . $pkg['name'] . ' programmée' . (post('exclude') === '1' ? ' ; ce poste est exclu de son déploiement de groupe.' : '.'));
            }
            $tab = '#sw';
            break;
        case 'pkg_allow':
            q('DELETE FROM package_exclusions WHERE agent_id = ? AND package_id = ?', [$id, (int)post('package_id')]);
            flash('Exception retirée : le logiciel sera de nouveau installé par son groupe.');
            $tab = '#deploy';
            break;
        case 'update_pkg':
            $pkg = row('SELECT * FROM packages WHERE id = ?', [(int)post('package_id')]);
            if ($pkg && queue_package_update($pkg, [$id])) flash('Mise à jour de « ' . $pkg['name'] . ' » lancée.');
            $tab = '#tasks';
            break;
        case 'update_ref':
            $u = row('SELECT * FROM software_updates WHERE agent_id = ? AND ref = ?', [$id, post('ref')]);
            if ($u && ($cmd = update_one_script($a['platform'], (string)$u['source'], (string)$u['ref']))) {
                create_task($id, 'script', ['shell' => $cmd[0], 'script' => $cmd[1], 'timeout' => 3600, 'name' => 'Mise à jour de ' . $u['name']]);
                flash('Mise à jour de « ' . $u['name'] . ' » lancée.');
            }
            $tab = '#tasks';
            break;
        case 'update_all':
            $n = update_everything($a);
            flash($n ? "Mise à jour de $n logiciel(s) lancée." : 'Rien à mettre à jour.', $n ? 'ok' : 'info');
            $tab = '#tasks';
            break;
        case 'ignore_ref':
            update_ignore_add(post('ref'));
            flash('« ' . post('ref') . ' » ne sera plus proposé à la mise à jour.');
            $tab = '#sw';
            break;
        case 'uninstall_sw':
            $name = (string)($_POST['name'] ?? '');
            if (!val('SELECT 1 FROM software WHERE agent_id = ? AND name = ?', [$id, $name])) { flash('Logiciel introuvable dans l\'inventaire.', 'err'); break; }
            $warn = queue_software_uninstall($id, $name);
            flash('Désinstallation de « ' . $name . ' » programmée — suivez-la dans l\'onglet Tâches.');
            foreach ($warn as $w) flash($w, 'info');
            $tab = '#tasks';
            break;
        case 'reset_state':
            q('DELETE FROM package_state WHERE agent_id = ? AND package_id = ?', [$id, (int)post('package_id')]);
            alert_resolve($id, 'deploy_' . (int)post('package_id'));
            flash('État réinitialisé : le paquet sera retenté au prochain passage de la politique.');
            $tab = '#deploy';
            break;
        case 'add_group':
            $gid = (int)post('group_id');
            if (val('SELECT 1 FROM pc_groups WHERE id = ? AND is_all = 0', [$gid])) group_add_member($gid, $id);
            $tab = '#groups';
            break;
        case 'remove_group':
            group_remove_member((int)post('group_id'), $id, 'manual');
            $tab = '#groups';
            break;
        case 'offline':
            set_offline_minutes([$id], post('offline_minutes', 'default'));
            flash('Alerte « hors ligne » de ce poste : ' . (post('offline_minutes') === 'default'
                ? 'valeur par défaut (' . offline_label((int)setting('offline_minutes', 15)) . ').' : offline_label((int)post('offline_minutes')) . '.'));
            $tab = '#info';
            break;
        case 'notes':
            db_update('agents', ['notes' => (string)($_POST['notes'] ?? '')], 'id = ?', [$id]);
            flash('Notes enregistrées.');
            $tab = '#info';
            break;
        case 'rustdesk_reset':
            db_update('agents', ['rustdesk_password' => null, 'rustdesk_hash' => null], 'id = ?', [$id]);
            flash('Un nouveau mot de passe RustDesk sera généré et appliqué au prochain contact.');
            break;
        case 'uninstall_agent':
            create_task($id, 'uninstall_agent', ['forget' => post('forget') === '1']);
            flash('Désinstallation de l\'agent programmée' . (signing_enabled() ? ' (à signer)' : '') . ' : elle se fera au prochain contact du poste'
                . (post('forget') === '1' ? ', puis le poste sera retiré de la console.' : '. La fiche du poste est conservée (historique).'));
            $tab = '#tasks';
            break;
        case 'delete':
            delete_agent($id);
            audit('agent.delete', $a['hostname']);
            flash('Poste ' . $a['hostname'] . ' supprimé. Si l\'agent est encore installé, il se réenrôlera : utilisez plutôt « Désinstaller l\'agent… ».');
            redirect(url('agents'));
    }
    audit('agent.' . $act, $a['hostname'] . ' ' . json_encode(array_diff_key($_POST, ['_csrf' => 1, 'script' => 1, 'notes' => 1]), JSON_UNESCAPED_UNICODE));
    redirect($self . $tab);
}

// ---- données --------------------------------------------------------------
$on = is_online($a);
$inv = json_decode((string)$a['inventory'], true) ?: [];
$software = rows('SELECT name, version, publisher, is_system FROM software WHERE agent_id = ? ORDER BY name', [$id]);
$groups = agent_groups($id);
$allGroups = rows('SELECT id, name, source FROM pc_groups WHERE is_all = 0 ORDER BY name');
$desired = desired_packages($a);
// répartition : installés par OpenVigie / applications / composants système
$swManaged = $swApps = $swSystem = [];
$matchers = [];
foreach ($desired as $p) if ($p['action'] === 'install') $matchers[(int)$p['id']] = package_sw_matcher($p);
// + logiciels installés par une tâche OpenVigie (déploiement ponctuel), même hors groupe
$extra = rows("SELECT p.* FROM package_state s JOIN packages p ON p.id = s.package_id WHERE s.agent_id = ? AND s.status = 'installed' AND s.action = 'install'", [$id]);
$managedPk = array_column(array_filter($desired, fn($p) => $p['action'] === 'install'), null, 'id');
foreach ($extra as $p) {
    if (isset($matchers[(int)$p['id']])) continue;
    $matchers[(int)$p['id']] = package_sw_matcher($p);
    $p['via'] = [];
    $managedPk[(int)$p['id']] = $p;
}
foreach ($software as $s) {
    foreach ($matchers as $pid => $m) {
        if ($m($s['name'])) { $swManaged[$pid][] = $s; continue 2; }
    }
    $sys = $s['is_system'] === null ? software_is_system($a['platform'], $s['name'], (string)$s['publisher']) : (bool)$s['is_system'];
    if ($sys) $swSystem[] = $s; else $swApps[] = $s;
}
// Linux : une application et ses paquets de la même famille (libreoffice-calc, libreoffice-core…) sont regroupés
$appGroups = [];
if ($a['platform'] === 'linux' && $swApps) {
    $installed = array_flip(array_column($software, 'name'));
    $roots = $shared = [];
    foreach ($swApps as $s) {
        $roots[$s['name']] = true;
        if (($k = strpos($s['name'], '-')) > 2) $shared[substr($s['name'], 0, $k)] = ($shared[substr($s['name'], 0, $k)] ?? 0) + 1;
    }
    foreach ($shared as $r => $n) if (isset($installed[$r]) || $n >= 2) $roots[$r] = true;
    $rootOf = function (string $n) use ($roots) {
        $best = null;
        foreach ($roots as $r => $_) if (($n === $r || str_starts_with($n, $r . '-')) && ($best === null || strlen($r) < strlen($best))) $best = $r;
        return $best;
    };
    $keep = [];
    foreach ($swSystem as $s) { if ($rootOf($s['name']) !== null) $swApps[] = $s; else $keep[] = $s; }
    $swSystem = $keep;
    foreach ($swApps as $s) $appGroups[$rootOf($s['name']) ?? $s['name']][] = $s;
    ksort($appGroups);
} else {
    foreach ($swApps as $s) $appGroups[$s['name']] = [$s];
}
$states = package_states($id);
$packages = rows('SELECT id, name, version FROM packages WHERE platform = ? ORDER BY name', [$a['platform']]);
$tasks = rows('SELECT t.*, p.name pkg FROM tasks t LEFT JOIN packages p ON p.id = t.package_id WHERE t.agent_id = ? ORDER BY t.id DESC LIMIT 60', [$id]);
$alerts = rows('SELECT * FROM alerts WHERE agent_id = ? AND resolved_at IS NULL ORDER BY created_at DESC', [$id]);
$groupNames = array_column(rows('SELECT id, name FROM pc_groups'), 'name', 'id');

$scriptShells = $a['platform'] === 'windows' ? ['powershell' => 'PowerShell', 'cmd' => 'cmd'] : ['sh' => 'sh', 'bash' => 'bash'];

layout_header($a['hostname'], 'agents');
$quick = '';
if ($a['rustdesk_id']) $quick .= '<a class="btn rd" href="' . url('rustdesk', ['id' => $id]) . '">▶ Prendre la main</a>';
if (can('tech')) {
    $f = fn($act, $label, $extra = '') => '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="' . $act . '"><button ' . $extra . '>' . $label . '</button></form>';
    $quick .= $f('inventory', '↻ Inventaire', 'title="Demander un inventaire complet"');
    $quick .= '<button type="button" onclick="document.querySelector(\'[data-tab=run]\').click()">›_ Script</button>';
    $quick .= '<details class="more"><summary class="btn">⋯</summary><div class="more-menu">'
        . $f('logs', 'Journal de l\'agent', 'title="Récupérer les dernières lignes du journal de l\'agent"')
        . $f('reboot', '⏻ Redémarrer', 'data-confirm="Redémarrer ' . h($a['hostname']) . ' ?"')
        . $f('shutdown', '⏼ Éteindre', 'data-confirm="Éteindre ' . h($a['hostname']) . ' ?"')
        . (can('admin') ? '<button type="button" onclick="document.getElementById(\'uninst-dlg\').showModal()">🗑 Désinstaller l\'agent…</button>' : '')
        . '<a href="' . url('hardware', ['model' => (string)$a['model']]) . '">Postes du même modèle</a>'
        . '</div></details>';
}
$facts = array_filter([
    trim(($a['manufacturer'] ?? '') . ' ' . ($a['model'] ?? '')),
    trim($a['os_name'] . ' ' . ($a['platform'] === 'windows' ? '' : $a['os_version'])),
    $a['ip'] ? '<span class="mono">' . h($a['ip']) . '</span>' : '',
    $a['logged_user'] ? '👤 ' . h($a['logged_user']) : '',
    $on && $a['uptime'] ? 'allumé depuis ' . fmt_duration((int)$a['uptime']) : '',
]);
?>
<div class="hero card">
  <div class="hero-ico"><?= device_icon($a['chassis'] ?? '', $a['model'] ?? '') ?><i class="dot <?= $on ? 'on' : '' ?>"></i></div>
  <div class="hero-main">
    <h1><?= h($a['hostname']) ?> <?= platform_badge($a['platform']) ?>
      <?php if (can('tech')): ?><form method="post" class="star-form"><?= csrf_field() ?><input type="hidden" name="act" value="critical"><input type="hidden" name="on" value="<?= (int)$a['critical'] ? '0' : '1' ?>">
        <button class="star <?= (int)$a['critical'] ? 'on' : '' ?>" title="<?= (int)$a['critical'] ? 'Poste critique — cliquer pour retirer' : 'Marquer comme poste critique (alerte critique et notification s\'il passe hors ligne)' ?>"><?= (int)$a['critical'] ? '★' : '☆' ?></button></form>
      <?php elseif ((int)$a['critical']): ?><span class="star on" title="Poste critique">★</span><?php endif; ?></h1>
    <div class="hero-state"><?= $on ? '<b class="ok">● En ligne</b>' : '<b class="off">● Hors ligne</b>' ?> <span class="muted">· vu <?= fmt_ago($a['last_seen'] ? (int)$a['last_seen'] : null) ?></span></div>
    <div class="hero-facts"><?php foreach ($facts as $i => $fct): ?><span><?= str_contains($fct, '<span') || str_starts_with($fct, '👤') ? $fct : h($fct) ?></span><?php endforeach; ?></div>
    <?php if ($groups): ?><div class="hero-groups"><?php $vis = array_values(array_filter($groups, fn($g) => empty($g['is_all']))); foreach (array_slice($vis, 0, 6) as $g): ?><a class="chip" href="<?= url('group', ['id' => $g['id']]) ?>"><?= h($g['name']) ?></a><?php endforeach; ?><?= count($vis) > 6 ? '<span class="muted small">+' . (count($vis) - 6) . '</span>' : '' ?></div><?php endif; ?>
  </div>
  <div class="hero-gauges">
    <?= gauge_ring($on ? $a['cpu_pct'] : null, 'Processeur') ?>
    <?= gauge_ring($on ? $a['mem_pct'] : null, 'Mémoire', $a['mem_total'] ? fmt_bytes($a['mem_total']) : '') ?>
    <?= gauge_ring($a['disk_pct'], 'Disque') ?>
  </div>
  <div class="hero-actions"><?= $quick ?></div>
</div>
<?php foreach ($alerts as $al): ?>
  <div class="flash <?= $al['level'] === 'critical' ? 'err' : 'info' ?>">⚠ <?= h($al['message']) ?> <span class="small">(<?= fmt_ago((int)$al['created_at']) ?>)</span></div>
<?php endforeach; ?>

<?php if (can('admin')): ?>
<dialog id="uninst-dlg" class="dlg">
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="uninstall_agent">
    <h2>Désinstaller OpenVigie de <?= h($a['hostname']) ?></h2>
    <p class="small">Au prochain contact, le poste retire l'agent : service, script d'arrêt, programme et configuration.
      Les logiciels déployés et RustDesk restent installés. Le poste ne sera plus inventorié, supervisé ni joignable par OpenVigie.</p>
    <label class="inline"><input type="checkbox" name="forget" value="1" checked> Retirer ensuite le poste de la console (historique supprimé)</label>
    <?php if (!is_online($a)): ?><p class="flash info">Le poste est hors ligne : la désinstallation se fera quand il se reconnectera.</p><?php endif; ?>
    <p style="display:flex;gap:8px;justify-content:flex-end"><button type="button" onclick="this.closest('dialog').close()">Annuler</button><button class="danger">Désinstaller l'agent</button></p>
  </form>
</dialog>
<?php endif; ?>
<div class="tabs">
  <a href="#" data-tab="info">Résumé</a>
  <a href="#" data-tab="mon">Supervision</a>
  <a href="#" data-tab="hw">Matériel</a>
  <a href="#" data-tab="sw">Logiciels (<?= count($matchers) + count($appGroups) ?>)<?= (int)$a['updates_count'] ? ' <b class="pill warn">' . (int)$a['updates_count'] . '</b>' : '' ?></a>
  <a href="#" data-tab="deploy">Déploiement (<?= count($desired) ?>)</a>
  <a href="#" data-tab="groups">Groupes (<?= count($groups) ?>)</a>
  <a href="#" data-tab="tasks">Tâches</a>
  <?php if (can('tech')): ?><a href="#" data-tab="run">Script</a><?php endif; ?>
</div>

<!-- Résumé -->
<div class="tab" id="tab-info">
<div class="grid g2">
  <div class="card">
    <h2>Système</h2>
    <dl class="kv">
      <dt>État</dt><dd><?= $on ? '<span class="badge ok">En ligne</span>' : '<span class="badge">Hors ligne</span>' ?> · vu <?= fmt_ago($a['last_seen'] ? (int)$a['last_seen'] : null) ?></dd>
      <dt>Système</dt><dd><?= h($a['os_name']) ?> <span class="muted"><?= h($a['os_version']) ?> · <?= h($a['arch']) ?></span></dd>
      <dt>Adresse IP</dt><dd class="mono"><?= h($a['ip']) ?> <span class="muted">(vue du serveur : <?= h($a['public_ip']) ?>)</span></dd>
      <dt>Adresse MAC</dt><dd class="mono"><?= h($a['mac']) ?></dd>
      <dt>Utilisateur</dt><dd><?= h($a['logged_user'] ?: '—') ?></dd>
      <dt>Uptime</dt><dd><?= fmt_duration($a['uptime'] ? (int)$a['uptime'] : null) ?></dd>
      <dt>Alerte hors ligne</dt><dd><?php if (can('tech')): ?>
        <form method="post" style="display:flex;gap:6px;align-items:center"><?= csrf_field() ?><input type="hidden" name="act" value="offline">
          <?= offline_select('offline_minutes', $a['offline_minutes']) ?><button class="sm">OK</button></form>
        <?php else: ?><?= h(offline_label(agent_offline_minutes($a))) ?><?php endif; ?></dd>
      <dt>Active Directory</dt><dd class="small"><?= h($a['ad_dn'] ?: '—') ?>
        <?php if (can('tech') && ($a['platform'] === 'windows' || ad_enabled())): ?>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="refresh_ou">
          <button class="sm" title="<?= $a['platform'] === 'windows' ? 'Le poste réapplique ses stratégies de groupe et remonte tout de suite son OU (sinon : toutes les 10 minutes)' : 'Interroge l\'annuaire Active Directory maintenant (sinon : synchronisation périodique)' ?>">↻ Actualiser l'OU</button></form>
        <?php if ($pendingOu = val("SELECT status FROM tasks WHERE agent_id = ? AND type = 'refresh_ou' AND status IN ('pending','sent','running') LIMIT 1", [$id])): ?>
          <span class="badge info">actualisation en cours…</span><?php endif; ?>
        <?php endif; ?></dd>
      <dt>Agent</dt><dd><?= agent_version_cell($a['agent_version']) ?> · enrôlé le <?= fmt_time((int)$a['enrolled_at']) ?>
        <?php if (agent_latest_version() !== '' && $a['agent_version'] !== agent_latest_version() && $on): ?>
          <div class="small muted">Si la mise à jour ne se fait pas en quelques minutes, relancez l'exécutable de l'agent sur le poste.</div><?php endif; ?></dd>
      <dt>Inventaire</dt><dd><?= fmt_time($a['inventory_at'] ? (int)$a['inventory_at'] : null) ?></dd>
      <dt>Identifiant machine</dt><dd class="mono small"><?= h($a['machine_id']) ?></dd>
    </dl>
  </div>
  <div class="card">
    <h2>Activité récente</h2>
    <?php
    $feed = [];
    foreach (array_slice($tasks, 0, 10) as $t) {
        $pl = json_decode((string)$t['payload'], true) ?: [];
        $what = $t['type'] === 'update' ? 'Mise à jour de ' . ($t['pkg'] ?: ($pl['name'] ?? '')) . (str_starts_with((string)$t['created_by'], 'auto') ? ' (automatique)' : '') : ($t['pkg'] ? ((($pl['action'] ?? 'install') === 'uninstall' ? 'Désinstallation de ' : 'Installation de ') . $t['pkg'])
            : ($t['type'] === 'script' ? 'Script' . (!empty($pl['name']) ? ' « ' . $pl['name'] . ' »' : '')
            : ($t['type'] === 'uninstall_software' ? 'Désinstallation de ' . ($pl['name'] ?? '') : (TASK_TYPES[$t['type']] ?? $t['type']))));
        $feed[] = ['ts' => (int)$t['created_at'], 'ico' => '↻', 'txt' => $what, 'st' => $t['status'], 'by' => $t['created_by'] ?? ''];
    }
    foreach (rows('SELECT * FROM alerts WHERE agent_id = ? ORDER BY created_at DESC LIMIT 6', [$id]) as $al) {
        $feed[] = ['ts' => (int)$al['created_at'], 'ico' => '⚠', 'txt' => $al['message'], 'st' => $al['resolved_at'] ? 'resolved' : 'alert', 'by' => ''];
    }
    usort($feed, fn($x, $y) => $y['ts'] <=> $x['ts']);
    $feed = array_slice($feed, 0, 10);
    ?>
    <?php if (!$feed): ?><p class="muted">Aucune activité pour l'instant.</p><?php else: ?>
    <ul class="feed">
      <?php foreach ($feed as $e): ?>
        <li class="<?= $e['st'] === 'alert' ? 'crit' : ($e['st'] === 'failed' ? 'crit' : '') ?>"><i><?= $e['ico'] ?></i>
          <div><?= h($e['txt']) ?> <?= $e['st'] === 'resolved' ? '<span class="badge ok">résolue</span>' : ($e['st'] === 'alert' ? '<span class="badge crit">en cours</span>' : status_badge($e['st'])) ?>
            <small class="muted"><?= fmt_ago($e['ts']) ?><?= $e['by'] ? ' · ' . h($e['by']) : '' ?></small></div></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="small muted" style="margin-bottom:0">Réseau : ↓ <?= fmt_rate($a['net_rx']) ?> · ↑ <?= fmt_rate($a['net_tx']) ?> —
      <a href="#mon" onclick="document.querySelector('[data-tab=mon]').click();return false">voir l'historique de supervision →</a></p>
  </div>
  <div class="card">
    <h2>Prise en main à distance</h2>
    <?php if ($a['rustdesk_id']): $pw = can('tech') ? dec($a['rustdesk_password']) : ''; ?>
      <dl class="kv">
        <dt>ID RustDesk</dt><dd class="mono"><b><?= h($a['rustdesk_id']) ?></b> <button class="sm" type="button" data-copy="<?= h($a['rustdesk_id']) ?>">Copier</button></dd>
        <?php if ($pw !== ''): ?>
        <dt>Mot de passe</dt><dd class="mono"><span id="rdpw" data-secret="<?= h($pw) ?>">••••••••••</span>
          <button class="sm" type="button" data-reveal="rdpw">Afficher</button> <button class="sm" type="button" data-copy="<?= h($pw) ?>">Copier</button></dd>
        <?php endif; ?>
        <?php if ($pw === '' && can('tech') && setting('rustdesk_manage_pw', '1') === '1'): ?>
        <dt>Mot de passe</dt><dd class="small muted">en cours de création — il apparaît ici au prochain contact de l'agent (≈ 1 min)</dd>
        <?php endif; ?>
        <dt>Configuration</dt><dd><?= $a['rustdesk_hash'] ? '<span class="badge ok">Appliquée sur le poste</span>' : '<span class="badge warn">En attente d\'application</span>' ?>
          <span class="small muted"><?= setting('rustdesk_host', '') !== '' ? 'serveur ' . h(setting('rustdesk_host')) : 'serveurs publics RustDesk' ?></span></dd>
        <?php if ($a['rustdesk_log'] && can('tech')): ?><dt>Dernière application</dt><dd><details><summary>Voir le retour de RustDesk</summary><pre><?= h($a['rustdesk_log']) ?></pre></details></dd><?php endif; ?>
      </dl>
      <p><a class="btn rd" href="<?= url('rustdesk', ['id' => $id]) ?>">▶ Se connecter</a>
      <?php if (can('tech')): ?>
        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="rustdesk_reset">
        <button class="sm" data-confirm="Générer un nouveau mot de passe RustDesk ?">Nouveau mot de passe</button></form>
      <?php endif; ?></p>
    <?php elseif ($a['rustdesk_installed']): ?>
      <p><span class="badge warn">Installé</span> RustDesk est présent sur le poste, mais son identifiant n'a pas encore été lu
        (le service RustDesk démarre ou n'a pas encore généré d'ID). L'agent réessaie chaque minute.</p>
      <?php if (can('tech')): ?><p class="small">Toujours rien après quelques minutes ? Cliquez sur <b>Journal</b> en haut de la page :
        l'agent y indique ce que RustDesk a répondu.</p><?php endif; ?>
    <?php else: ?>
      <p class="muted">RustDesk n'est pas détecté sur ce poste<?= $on ? '' : ' (poste hors ligne)' ?>. Déployez le paquet RustDesk via un groupe
      (voir <a href="<?= url('packages') ?>">Logiciels</a>) : l'agent le configurera automatiquement.</p>
    <?php endif; ?>
    <?php if (setting('rustdesk_host', '') === '' && can('admin')): ?>
      <p class="small" style="color:var(--warn)">⚠ Aucun serveur RustDesk n'est configuré : les postes utiliseront les serveurs publics de RustDesk.
        Renseignez le vôtre dans <a href="<?= url('settings') ?>#rustdesk">Réglages › RustDesk</a>.</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2>Notes</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="notes">
      <textarea name="notes" style="font-family:inherit" <?= can('tech') ? '' : 'readonly' ?>><?= h($a['notes']) ?></textarea>
      <?php if (can('tech')): ?><p><button>Enregistrer</button></p><?php endif; ?>
    </form>
    <?php if (can('admin')): ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="delete">
      <button class="danger sm" data-confirm="Supprimer définitivement ce poste et son historique ?">Supprimer ce poste</button></form>
    <?php endif; ?>
  </div>
</div>
</div>

<!-- Supervision -->
<div class="tab" id="tab-mon">
  <div class="mon-bar" id="mon-bar">
    <span class="seg"><?php foreach (['1h' => '1 h', '6h' => '6 h', '24h' => '24 h', '7j' => '7 j', '30j' => '30 j', '90j' => '90 j', '1an' => '1 an'] as $k => $l): ?>
      <button type="button" data-range="<?= $k ?>" class="<?= $k === '24h' ? 'on' : '' ?>"><?= $l ?></button><?php endforeach; ?></span>
    <span class="mon-dates"><input type="date" id="d-from" title="Du"> → <input type="date" id="d-to" title="Au"><button type="button" class="sm" id="d-apply">Afficher</button></span>
    <button type="button" class="sm" id="zoom-reset" style="display:none">⤺ Annuler le zoom</button>
    <?php if (can('tech')): ?><button type="button" id="live" class="sm">● Temps réel (5 s)</button><?php endif; ?>
    <a class="btn sm" id="csv" href="#">⬇ CSV</a>
    <span class="small muted" id="mon-upd" style="margin-left:auto"></span>
  </div>
  <div class="mon-tiles" id="tiles">
    <div class="kpi"><span>Disponibilité</span><b id="t-avail">—</b><small class="muted">temps en ligne sur la période</small></div>
    <div class="kpi"><span>Processeur</span><b id="t-cpu">—</b><small class="muted" id="t-cpu2"></small></div>
    <div class="kpi"><span>Mémoire</span><b id="t-mem">—</b><small class="muted" id="t-mem2"></small></div>
    <div class="kpi"><span>Réseau ↓ / ↑</span><b id="t-net" style="font-size:19px">—</b><small class="muted" id="t-net2"></small></div>
    <div class="kpi"><span>Disque le plus plein</span><b id="t-disk">—</b><small class="muted" id="t-disk2"></small></div>
  </div>
  <p class="small muted" id="mon-src"></p>
  <div class="grid charts2">
    <div class="card"><h2>Processeur (%)</h2><div id="c-cpu"></div></div>
    <div class="card"><h2>Mémoire utilisée (%)</h2><div id="c-mem"></div></div>
    <div class="card"><h2>Réseau (débit)</h2><div id="c-net"></div></div>
    <div class="card"><h2>Disque le plus plein (%)</h2><div id="c-disk"></div></div>
  </div>
  <div class="grid g2">
    <div class="card"><h2>Volumes</h2>
      <table id="vols"><thead><tr><th>Volume</th><th>Système</th><th>Taille</th><th>Libre</th><th style="width:40%">Occupation</th></tr></thead><tbody></tbody></table>
    </div>
    <div class="card"><h2>Alertes sur la période</h2><div id="mon-alerts" class="small"></div></div>
  </div>
  <div class="card" id="proc-card">
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
      <h2 style="margin:0">Processus</h2>
      <?php if (can('tech')): ?><button type="button" class="sm primary" id="proc-go">▶ Afficher les processus en direct</button><?php endif; ?>
      <label class="inline small"><input type="checkbox" id="proc-group" checked> Regrouper par programme</label>
      <input type="search" id="proc-q" class="sm" placeholder="Filtrer…" style="width:180px">
      <span class="small muted" id="proc-info" style="margin-left:auto"></span>
    </div>
    <p class="small muted" style="margin:6px 0 0">Relevé uniquement pendant que cette liste est ouverte (toutes les 5 s, quelques millisecondes sur le poste),
      arrêté automatiquement 2 minutes après la fermeture de la page. Le %CPU apparaît à partir du deuxième relevé.</p>
    <div style="max-height:520px;overflow:auto;margin-top:8px">
      <table id="proc-t" class="small"><thead><tr>
        <th data-k="1" style="cursor:pointer">Programme</th><th data-k="0" style="cursor:pointer">PID</th><th data-k="2" style="cursor:pointer">Utilisateur</th>
        <th data-k="3" style="cursor:pointer;text-align:right">Mémoire ▼</th><th style="width:18%">% de la RAM</th><th data-k="4" style="cursor:pointer;text-align:right">CPU</th>
      </tr></thead><tbody><tr><td colspan="6" class="muted">Aucun relevé.</td></tr></tbody></table>
    </div>
  </div>
</div>

<!-- Matériel -->
<div class="tab" id="tab-hw">
<?php if ($a['inventory_error']): ?>
  <div class="flash info"><b>Certaines informations n'ont pas pu être collectées :</b><pre style="margin:6px 0 0"><?= h($a['inventory_error']) ?></pre>
  <?php if (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="logs"><button class="sm">Récupérer le journal de l'agent</button></form><?php endif; ?></div>
<?php endif; ?>
<?php if (!$inv): ?><div class="card"><p class="muted">Inventaire pas encore reçu<?= $on ? ' — il est envoyé quelques minutes après le démarrage de l\'agent.' : '.' ?></p>
  <?php if (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="inventory"><button class="sm">Demander l'inventaire</button></form>
  <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="logs"><button class="sm">Récupérer le journal de l'agent</button></form><?php endif; ?></div><?php else:
  $sys = $inv['system'] ?? []; $bios = $inv['bios'] ?? []; $cpu = $inv['cpu'] ?? []; $mem = $inv['memory'] ?? []; $os = $inv['os'] ?? [];
  $ch = strtolower((string)($sys['chassis'] ?? ''));
  $ico = str_contains($ch, 'portable') || str_contains($ch, 'convertible') || str_contains($ch, 'tablette') ? '💻'
      : (str_contains($ch, 'serveur') ? '🗄' : (str_contains($ch, 'vm') || stripos((string)($sys['model'] ?? ''), 'virtual') !== false ? '☁' : '🖥'));
  $diskTotal = array_sum(array_map(fn($d) => (int)($d['size'] ?? 0), $inv['disks'] ?? []));
  $sec = $inv['security'] ?? []; ?>
<div class="hw-id card">
  <div class="hw-ico"><?= $ico ?></div>
  <div class="hw-main">
    <div class="small muted"><?= h($sys['manufacturer'] ?? '') ?><?= !empty($sys['chassis']) ? ' · ' . h($sys['chassis']) : '' ?></div>
    <div class="hw-model"><?= h($sys['model'] ?? 'Modèle inconnu') ?></div>
    <div class="small">N° de série <span class="mono"><b><?= h($sys['serial'] ?? '—') ?></b></span>
      <?php if (!empty($sys['serial'])): ?><button type="button" class="sm" data-copy="<?= h($sys['serial']) ?>">Copier</button><?php endif; ?></div>
    <div class="hw-chips">
      <?php if (!empty($cpu['name'])): ?><span class="chip">⚙ <?= h($cpu['name']) ?><?= isset($cpu['cores']) ? ' · ' . (int)$cpu['cores'] . ' cœurs' : '' ?></span><?php endif; ?>
      <?php if (!empty($mem['total'])): ?><span class="chip">▦ <?= fmt_bytes($mem['total']) ?> de RAM<?= !empty($mem['modules']) ? ' (' . count($mem['modules']) . ' barrette' . (count($mem['modules']) > 1 ? 's' : '') . ')' : '' ?></span><?php endif; ?>
      <?php if ($diskTotal): ?><span class="chip">⛁ <?= fmt_bytes($diskTotal) ?> de stockage</span><?php endif; ?>
      <?php if (!empty($os['name'])): ?><span class="chip"><?= platform_badge($a['platform']) ?> <?= h($os['name'] . ' ' . ($os['version'] ?? '')) ?></span><?php endif; ?>
      <?php foreach (['BitLocker', 'FileVault', 'TPM', 'Secure Boot'] as $k): if (isset($sec[$k])): $v = $sec[$k]; $good = is_bool($v) ? $v : (stripos((string)$v, 'non') === false && stripos((string)$v, 'inactif') === false && stripos((string)$v, 'off') === false); ?>
        <span class="chip <?= $good ? 'ok' : 'crit' ?>"><?= $good ? '✔' : '✘' ?> <?= h($k) ?></span>
      <?php endif; endforeach; ?>
    </div>
  </div>
  <div class="hw-side small muted">
    Inventaire du <?= fmt_time($a['inventory_at'] ? (int)$a['inventory_at'] : null) ?><br>(<?= fmt_ago($a['inventory_at'] ? (int)$a['inventory_at'] : null) ?>)
    <?php if (can('tech')): ?><form method="post" style="margin-top:6px"><?= csrf_field() ?><input type="hidden" name="act" value="inventory"><button class="sm">↻ Rafraîchir</button></form><?php endif; ?>
    <a class="small" href="<?= url('hardware', ['model' => $a['model'] ?? '']) ?>">Autres postes de ce modèle →</a>
  </div>
</div>
<div class="grid g2">
  <div class="card"><h2>Machine</h2><dl class="kv">
    <dt>Fabricant</dt><dd><?= h($sys['manufacturer'] ?? '') ?></dd>
    <dt>Modèle</dt><dd><?= h($sys['model'] ?? '') ?></dd>
    <dt>N° de série</dt><dd class="mono"><?= h($sys['serial'] ?? '') ?></dd>
    <dt>Type</dt><dd><?= h($sys['chassis'] ?? '') ?></dd>
    <dt>BIOS / Firmware</dt><dd><?= h(trim(($bios['vendor'] ?? '') . ' ' . ($bios['version'] ?? '') . ' ' . ($bios['date'] ?? ''))) ?></dd>
    <dt>Processeur</dt><dd><?= h($cpu['name'] ?? '') ?> <span class="muted"><?= isset($cpu['cores']) ? (int)$cpu['cores'] . ' cœurs' . (!empty($cpu['threads']) ? ' / ' . (int)$cpu['threads'] . ' threads' : '') : '' ?></span></dd>
    <dt>Mémoire</dt><dd><?= fmt_bytes($mem['total'] ?? 0) ?></dd>
    <dt>Système</dt><dd><?= h(($os['name'] ?? '') . ' ' . ($os['version'] ?? '')) ?> <span class="muted"><?= h($os['build'] ?? '') ?></span></dd>
    <dt>Installé le</dt><dd><?= h($os['install_date'] ?? '') ?></dd>
    <dt>Domaine / groupe</dt><dd><?= h($inv['domain'] ?? '') ?></dd>
  </dl></div>
  <div class="card"><h2>Barrettes mémoire</h2>
    <?php if (empty($mem['modules'])): ?><p class="muted">Non disponible.</p><?php else: ?>
    <table><thead><tr><th>Emplacement</th><th>Taille</th><th>Vitesse</th><th>Fabricant</th><th>Référence</th></tr></thead><tbody>
    <?php foreach ($mem['modules'] as $m): ?><tr><td><?= h($m['slot'] ?? '') ?></td><td><?= fmt_bytes($m['size'] ?? 0) ?></td>
      <td><?= h(($m['speed'] ?? '') ? $m['speed'] . ' MHz' : '') ?></td><td><?= h($m['manufacturer'] ?? '') ?></td><td class="mono small"><?= h($m['part'] ?? '') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </div>
  <div class="card"><h2>Disques physiques</h2>
    <table><thead><tr><th>Modèle</th><th>Taille</th><th>Type</th><th>N° série</th><th>Santé</th></tr></thead><tbody>
    <?php foreach ($inv['disks'] ?? [] as $d): ?><tr><td><?= h($d['model'] ?? $d['name'] ?? '') ?></td><td><?= fmt_bytes($d['size'] ?? 0) ?></td>
      <td><?= h($d['type'] ?? '') ?></td><td class="mono small"><?= h($d['serial'] ?? '') ?></td><td><?= h($d['health'] ?? '') ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>
  <div class="card"><h2>Volumes</h2>
    <table><thead><tr><th>Point de montage</th><th>FS</th><th>Taille</th><th>Libre</th><th>Occupation</th></tr></thead><tbody>
    <?php foreach ($inv['volumes'] ?? [] as $v): $used = ($v['size'] ?? 0) > 0 ? 100 - ($v['free'] ?? 0) * 100 / $v['size'] : null; ?>
      <tr><td class="mono"><?= h($v['mount'] ?? '') ?></td><td><?= h($v['fs'] ?? '') ?></td><td><?= fmt_bytes($v['size'] ?? 0) ?></td>
      <td><?= fmt_bytes($v['free'] ?? 0) ?></td><td style="min-width:120px"><?= pct_bar($used) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>
  <div class="card"><h2>Réseau</h2>
    <table><thead><tr><th>Interface</th><th>MAC</th><th>Adresses</th></tr></thead><tbody>
    <?php foreach ($inv['network'] ?? [] as $n): ?><tr><td><?= h($n['name'] ?? '') ?></td><td class="mono"><?= h($n['mac'] ?? '') ?></td>
      <td class="mono small"><?= h(implode(', ', (array)($n['ips'] ?? []))) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div>
  <div class="card"><h2>Carte graphique &amp; écrans</h2>
    <ul><?php foreach ($inv['gpu'] ?? [] as $g): ?><li><?= h(is_array($g) ? ($g['name'] ?? '') : $g) ?></li><?php endforeach; ?></ul>
    <?php if (!empty($inv['monitors'])): ?><table><thead><tr><th>Écran</th><th>N° série</th></tr></thead><tbody>
      <?php foreach ($inv['monitors'] as $m): ?><tr><td><?= h(($m['manufacturer'] ?? '') . ' ' . ($m['model'] ?? '')) ?></td><td class="mono small"><?= h($m['serial'] ?? '') ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
    <?php if (!empty($inv['printers'])): ?><h2 style="margin-top:12px">Imprimantes</h2><ul>
      <?php foreach ($inv['printers'] as $p): ?><li><?= h(is_array($p) ? ($p['name'] ?? '') : $p) ?></li><?php endforeach; ?></ul><?php endif; ?>
  </div>
  <?php if (!empty($inv['hotfixes'])): ?>
  <div class="card"><h2>Correctifs Windows (<?= count($inv['hotfixes']) ?>)</h2>
    <p class="small mono"><?= h(implode(' · ', array_map(fn($x) => is_array($x) ? ($x['id'] ?? '') : $x, $inv['hotfixes']))) ?></p></div>
  <?php endif; ?>
  <?php if (!empty($inv['security'])): ?>
  <div class="card"><h2>Sécurité</h2><dl class="kv">
    <?php foreach ($inv['security'] as $k => $v): ?><dt><?= h($k) ?></dt><dd><?= h(is_array($v) ? implode(', ', $v) : (is_bool($v) ? ($v ? 'Oui' : 'Non') : $v)) ?></dd><?php endforeach; ?>
  </dl></div>
  <?php endif; ?>
</div>
<details><summary>Données brutes de l'inventaire</summary><pre><?= h(json_encode($inv, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details>
<?php endif; ?>
</div>

<!-- Logiciels -->
<div class="tab" id="tab-sw">
  <?php $updPk = rows('SELECT u.*, p.name, p.auto_update FROM package_updates u JOIN packages p ON p.id = u.package_id WHERE u.agent_id = ? ORDER BY p.name', [$id]);
  $updAll = visible_sw_updates(rows('SELECT * FROM software_updates WHERE agent_id = ? ORDER BY name', [$id]));
  $updPkRefs = array_flip(array_map('strtolower', array_column(rows('SELECT p.ref FROM package_updates u JOIN packages p ON p.id = u.package_id WHERE u.agent_id = ?', [$id]), 'ref'))); ?>
  <div class="card">
    <div class="card-head"><h2>Mises à jour disponibles <?= $updAll || $updPk ? '<span class="badge warn">' . (count($updAll) + count($updPk)) . '</span>' : '' ?></h2>
      <?php if (can('tech') && ($updAll || $updPk)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_all">
        <button class="sm primary" data-confirm="Installer maintenant toutes les mises à jour disponibles sur <?= h($a['hostname']) ?> ? Des logiciels ouverts peuvent être fermés.">⟳ Tout mettre à jour maintenant</button></form><?php endif; ?></div>
    <?php if ($a['updates_at'] === null && !$updPk): ?>
      <p class="muted">Pas encore analysé (agent 0.4.1 ou plus récent requis).</p>
    <?php elseif (!$updAll && !$updPk): ?>
      <p>✓ <?= update_scope() === 'all' ? 'Tous les logiciels sont à jour' : 'Les logiciels du catalogue sont à jour' ?> <span class="small muted">(vérifié <?= fmt_ago((int)$a['updates_at']) ?>)</span></p>
    <?php else: ?>
      <table><thead><tr><th>Logiciel</th><th>Installée</th><th>Disponible</th><th></th></tr></thead><tbody>
      <?php foreach ($updPk as $u): ?>
        <tr><td><b><?= h($u['name']) ?></b> <span class="badge info">catalogue</span> <?= $u['auto_update'] ? '<span class="small muted">· automatique ' . h(update_mode_label()) . '</span>' : '' ?>
          <?= $u['failures'] ? '<div class="small" style="color:var(--crit)">' . (int)$u['failures'] . ' échec(s) — ' . h(mb_substr((string)$u['last_error'], -160)) . '</div>' : '' ?></td>
          <td class="mono small"><?= h($u['installed'] ?: '—') ?></td><td class="mono small"><b><?= h($u['available'] ?: '?') ?></b></td>
          <td><?php if (can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_pkg"><input type="hidden" name="package_id" value="<?= $u['package_id'] ?>"><button class="sm">⟳ Mettre à jour</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($updAll as $u): if (isset($updPkRefs[strtolower((string)$u['ref'])])) continue; ?>
        <tr><td><?= h($u['name'] ?: $u['ref']) ?> <span class="small muted mono"><?= h($u['ref']) ?></span></td>
          <td class="mono small"><?= h($u['version']) ?></td><td class="mono small"><b><?= h($u['available']) ?></b></td>
          <td><?php if (can('tech') && update_one_script($a['platform'], (string)$u['source'], (string)$u['ref'])): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_ref"><input type="hidden" name="ref" value="<?= h($u['ref']) ?>"><button class="sm">⟳ Mettre à jour</button></form><?php endif; ?>
            <?php if (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="ignore_ref"><input type="hidden" name="ref" value="<?= h($u['ref']) ?>"><button class="sm" title="Ne plus proposer ce logiciel">Ignorer</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p class="small muted" style="margin-bottom:0">Vérifié <?= fmt_ago((int)$a['updates_at']) ?>. Les logiciels du catalogue marqués « Maintenir à jour » s'installent seuls <?= h(update_mode_label()) ?>.</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="filters"><input id="swfilter" placeholder="Filtrer…" style="min-width:280px">
      <span class="small muted">Liste du <?= fmt_time($a['inventory_at'] ? (int)$a['inventory_at'] : null) ?> (<?= fmt_ago($a['inventory_at'] ? (int)$a['inventory_at'] : null) ?>) —
        mise à jour automatique dès qu'un logiciel change (contrôle toutes les 30 min)</span>
      <?php if (can('tech')): ?><form method="post" style="display:inline;margin-left:auto"><?= csrf_field() ?><input type="hidden" name="act" value="inventory"><button class="sm">↻ Rafraîchir maintenant</button></form><?php endif; ?></div>
    <?php $pendingUn = array_flip(array_map(fn($t) => (json_decode((string)$t['payload'], true) ?: [])['name'] ?? '',
        array_filter($tasks, fn($t) => $t['type'] === 'uninstall_software' && in_array($t['status'], ['pending', 'sent', 'running'], true)))); ?>
    <?php $dstates = package_states($id); $byId = $managedPk; ?>
    <div class="seg sw-seg" style="margin:4px 0 10px">
      <button type="button" data-sw="managed" class="on">⬢ Installés par OpenVigie (<?= count($matchers) ?>)</button>
      <button type="button" data-sw="apps">Applications (<?= count($appGroups) ?>)</button>
      <button type="button" data-sw="system">Composants système (<?= count($swSystem) ?>)</button>
    </div>
    <?php $pendingPk = []; foreach ($tasks as $t) if ($t['type'] === 'package' && $t['package_id'] && in_array($t['status'], ['pending', 'unsigned', 'sent', 'running'], true)) $pendingPk[(int)$t['package_id']] = (json_decode((string)$t['payload'], true) ?: [])['action'] ?? 'install'; ?>
    <div class="tbl-wrap" data-swl="managed"><table class="swt"><thead><tr><th>Logiciel du catalogue</th><th>Version installée</th><th>Via le(s) groupe(s)</th><th>État</th><th></th></tr></thead><tbody>
    <?php if (!$matchers): ?><tr><td colspan="4" class="muted">Aucun logiciel déployé sur ce poste par OpenVigie. <a href="#" onclick="document.querySelector('[data-tab=deploy]').click();return false">Déployer un logiciel →</a></td></tr><?php endif; ?>
    <?php foreach ($matchers as $pid => $m): $p = $byId[$pid]; $st = $dstates[$pid] ?? null; $sws = $swManaged[$pid] ?? []; ?>
      <tr><td><a href="<?= url('package', ['id' => $pid]) ?>"><b><?= h($p['name']) ?></b></a>
          <?php if (count($sws) > 1): ?><details class="small"><summary class="muted"><?= count($sws) ?> paquets liés</summary><?= h(implode(', ', array_column($sws, 'name'))) ?></details><?php endif; ?></td>
        <td class="mono small"><?= $sws ? h($sws[0]['version']) : '<span class="muted">—</span>' ?></td>
        <td class="small"><?= $p['via'] ? h(implode(', ', array_map(fn($g) => (string)val('SELECT name FROM pc_groups WHERE id = ?', [$g]), $p['via']))) : '<span class="muted">déploiement ponctuel</span>' ?></td>
        <td><?= $st ? status_badge($st['status']) : status_badge('pending') ?></td>
        <td style="text-align:right;white-space:nowrap">
        <?php if (($pendingPk[$pid] ?? '') === 'uninstall'): ?><span class="badge warn">désinstallation en cours</span>
        <?php elseif (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_remove"><input type="hidden" name="package_id" value="<?= $pid ?>">
          <input type="hidden" name="exclude" value="<?= $p['via'] ? '1' : '0' ?>">
          <button class="sm danger" data-confirm="<?= h($p['via']
            ? 'Désinstaller « ' . $p['name'] . ' » de ' . $a['hostname'] . ' ? Il est déployé par un groupe : ce poste sera exclu de ce déploiement (réversible dans l\'onglet Déploiement).'
            : 'Désinstaller « ' . $p['name'] . ' » de ' . $a['hostname'] . ' ?') ?>">Désinstaller</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div class="tbl-wrap" data-swl="apps" hidden><table class="swt"><thead><tr><th>Nom</th><th>Version</th><th>Éditeur</th><th></th></tr></thead><tbody>
    <?php if (!$appGroups): ?><tr><td colspan="4" class="muted">Aucune autre application.</td></tr><?php endif; ?>
    <?php foreach ($appGroups as $root => $grp): $main = current(array_filter($grp, fn($x) => $x['name'] === $root)) ?: $grp[0]; ?>
      <tr><td><?= h($root) ?>
          <?php if (count($grp) > 1): ?><details class="small"><summary class="muted"><?= count($grp) ?> paquets</summary><?= h(implode(', ', array_column($grp, 'name'))) ?></details><?php endif; ?></td>
        <td class="mono small"><?= h($main['version']) ?></td><td class="small"><?= h($main['publisher']) ?></td>
        <td style="text-align:right;white-space:nowrap"><?php if (isset($pendingUn[$main['name']])): ?><span class="badge warn">désinstallation en cours</span>
        <?php elseif (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="uninstall_sw"><input type="hidden" name="name" value="<?= h($main['name']) ?>">
          <button class="sm danger" data-confirm="Désinstaller « <?= h($main['name']) ?> » de <?= h($a['hostname']) ?> ?">Désinstaller</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php foreach (['system' => $swSystem] as $kind => $list): ?>
    <div class="tbl-wrap" data-swl="<?= $kind ?>" hidden><table class="swt"><thead><tr><th>Nom</th><th>Version</th><th>Éditeur</th><th></th></tr></thead><tbody>
    <?php if ($kind === 'system'): ?><tr><td colspan="4" class="small muted">Bibliothèques, pilotes, polices et composants fournis avec le système ou installés comme dépendances. Mieux vaut ne pas y toucher.</td></tr><?php endif; ?>
    <?php foreach ($list as $s): ?><tr><td><?= h($s['name']) ?></td><td class="mono small"><?= h($s['version']) ?></td><td class="small"><?= h($s['publisher']) ?></td>
      <td style="text-align:right;white-space:nowrap"><?php if (isset($pendingUn[$s['name']])): ?><span class="badge warn">désinstallation en cours</span>
      <?php elseif (can('tech') && $kind === 'apps'): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="uninstall_sw"><input type="hidden" name="name" value="<?= h($s['name']) ?>">
        <button class="sm danger" data-confirm="Désinstaller « <?= h($s['name']) ?> » de <?= h($a['hostname']) ?> ?">Désinstaller</button></form><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endforeach; ?>
    <script>
    (function () {
      var seg = document.querySelectorAll('.sw-seg button'), f = document.getElementById('swfilter');
      function show(k) {
        seg.forEach(function (b) { b.classList.toggle('on', b.dataset.sw === k); });
        document.querySelectorAll('[data-swl]').forEach(function (d) { d.hidden = d.dataset.swl !== k; });
      }
      seg.forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.sw); }); });
      <?php if (!$matchers): ?>show('apps');<?php endif; ?>
      f.addEventListener('input', function () {
        var v = f.value.toLowerCase();
        document.querySelectorAll('table.swt tbody tr').forEach(function (r) { r.style.display = !v || r.textContent.toLowerCase().indexOf(v) >= 0 ? '' : 'none'; });
      });
    })();
    </script>
  </div>
</div>

<!-- Déploiement -->
<div class="tab" id="tab-deploy">
  <?php $excl = rows('SELECT x.*, p.name FROM package_exclusions x JOIN packages p ON p.id = x.package_id WHERE x.agent_id = ? ORDER BY p.name', [$id]); ?>
  <?php if ($excl): ?>
  <div class="card">
    <h2>Exceptions pour ce poste</h2>
    <p class="small muted" style="margin-top:0">Logiciels déployés par un groupe du poste, mais désinstallés de ce poste à la demande : ils n'y sont plus réinstallés.</p>
    <table><tbody><?php foreach ($excl as $x): ?><tr><td><a href="<?= url('package', ['id' => $x['package_id']]) ?>"><?= h($x['name']) ?></a></td>
      <td class="small muted">exclu par <?= h((string)$x['created_by']) ?> <?= fmt_ago((int)$x['created_at']) ?></td>
      <td style="text-align:right"><?php if (can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="pkg_allow"><input type="hidden" name="package_id" value="<?= $x['package_id'] ?>">
        <button class="sm" data-confirm="Retirer l'exception ? Le logiciel sera réinstallé sur ce poste par son groupe.">Réinstaller via le groupe</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table>
  </div>
  <?php endif; ?>
  <div class="card">
    <h2>Logiciels attendus selon les groupes</h2>
    <?php if (!$desired): ?><p class="muted">Aucun logiciel affecté aux groupes de ce poste.</p><?php else: ?>
    <table><thead><tr><th>Logiciel</th><th>Action</th><th>Via le(s) groupe(s)</th><th>État</th><th>Tentatives</th><th>Détail</th><th></th></tr></thead><tbody>
    <?php foreach ($desired as $p): $st = $states[(int)$p['id']] ?? null; ?>
      <tr><td><a href="<?= url('package', ['id' => $p['id']]) ?>"><?= h($p['name']) ?></a> <span class="muted"><?= h($p['version']) ?></span></td>
        <td><?= $p['action'] === 'install' ? 'Installer' : 'Désinstaller' ?></td>
        <td class="small"><?= h(implode(', ', array_map(fn($g) => $groupNames[$g] ?? $g, $p['via']))) ?></td>
        <td><?= $st && $st['action'] === $p['action'] ? status_badge($st['status']) : status_badge('pending') ?></td>
        <td><?= $st ? (int)$st['attempts'] : 0 ?><?= $st && $st['status'] === 'failed' && $st['attempts'] >= MAX_ATTEMPTS ? ' <span class="badge crit">bloqué</span>' : '' ?></td>
        <td class="small muted"><?= h(mb_strimwidth((string)($st['message'] ?? ''), 0, 120, '…')) ?></td>
        <td><?php if ($st && can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="reset_state">
          <input type="hidden" name="package_id" value="<?= (int)$p['id'] ?>"><button class="sm">Retenter</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </div>
  <?php if (can('tech')): ?>
  <div class="card">
    <h2>Action ponctuelle</h2>
    <form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="act" value="package">
      <div><label>Logiciel (<?= PLATFORMS[$a['platform']] ?? '' ?>)</label><select name="package_id" class="w100" required>
        <?php foreach ($packages as $p): ?><option value="<?= $p['id'] ?>"><?= h($p['name'] . ' ' . $p['version']) ?></option><?php endforeach; ?></select></div>
      <div style="flex:0 0 180px"><label>Action</label><select name="action" class="w100"><option value="install">Installer</option><option value="uninstall">Désinstaller</option></select></div>
      <div style="flex:0 0 auto"><button class="primary">Programmer</button></div>
    </form>
    <p class="help">Pour un déploiement durable, affectez plutôt le logiciel à un groupe : l'agent le réinstallera s'il est supprimé.</p>
  </div>
  <?php endif; ?>
</div>

<!-- Groupes -->
<div class="tab" id="tab-groups">
  <div class="card">
    <table><thead><tr><th>Groupe</th><th>Type</th><th>Appartenance</th><th></th></tr></thead><tbody>
    <?php foreach ($groups as $g): ?>
      <tr><td><a href="<?= url('group', ['id' => $g['id']]) ?>"><?= h($g['name']) ?></a></td>
        <td><span class="badge"><?= h(GROUP_SOURCES[$g['source']] ?? $g['source']) ?></span></td>
        <td class="small"><?= h(implode(', ', array_map(fn($s) => $s === 'auto' ? 'Automatique' : (MEMBER_SOURCES[$s] ?? $s), $g['sources']))) ?></td>
        <td><?php if (in_array('manual', $g['sources'], true) && can('tech')): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="remove_group"><input type="hidden" name="group_id" value="<?= $g['id'] ?>">
          <button class="sm danger">Retirer</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php if (can('tech')): ?>
    <form method="post" class="form-row" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="act" value="add_group">
      <div><select name="group_id" class="w100"><?php foreach ($allGroups as $g): ?><option value="<?= $g['id'] ?>"><?= h($g['name']) ?></option><?php endforeach; ?></select></div>
      <div style="flex:0 0 auto"><button>Ajouter au groupe</button></div>
    </form>
    <p class="help">Les appartenances AD sont gérées automatiquement (DN remonté par l'agent Windows ou synchronisation LDAP).</p>
    <?php endif; ?>
  </div>
</div>

<!-- Tâches -->
<div class="tab" id="tab-tasks">
  <div class="card"><?php $showHost = false; include __DIR__ . '/_tasks_table.php'; ?></div>
</div>

<?php if (can('tech')): ?>
<div class="tab" id="tab-run">
  <div class="card">
    <h2>Exécuter un script</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="script">
      <div class="form-row">
        <div style="flex:0 0 200px"><label>Interpréteur</label><select name="shell" id="run-shell" class="w100">
          <?php foreach ($scriptShells as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select></div>
        <div style="flex:0 0 160px"><label>Délai max (s)</label><input type="number" name="timeout" value="600" min="10" class="w100"></div>
        <div style="flex:1 1 320px"><label>Bibliothèque</label><?= script_picker('run-script', 'run-shell', $a['platform']) ?></div>
      </div>
      <label>Script (exécuté en <?= $a['platform'] === 'windows' ? 'SYSTEM' : 'root' ?>)</label>
      <textarea name="script" id="run-script" rows="12" class="mono" placeholder="<?= $a['platform'] === 'windows' ? 'Get-Process | Sort CPU -Desc | Select -First 10' : 'df -h; uptime' ?>"></textarea>
      <p><button class="primary">Exécuter</button></p>
    </form>
  </div>
</div>
<?php endif; ?>
<script src="assets/charts.js?v=<?= APP_VERSION ?>"></script>
<script>
// Processus : relevés en direct tant que la liste est affichée
(function () {
  var id = <?= $id ?>, csrf = <?= json_encode(csrf_token()) ?>, $ = function (x) { return document.getElementById(x); };
  var data = null, sortK = 3, sortDesc = true, watching = false, poll = null, lastExtend = 0, open = {};
  try { if (localStorage.getItem('ov-proc-group') === '0') $('proc-group').checked = false; } catch (e) {}
  function fmt(b) { return b >= 1073741824 ? (b / 1073741824).toFixed(2) + ' Go' : (b / 1048576).toFixed(b >= 104857600 ? 0 : 1) + ' Mo'; }
  function esc(t) { return (t == null ? '' : String(t)).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function render() {
    var tb = $('proc-t').tBodies[0];
    if (!data || !data.list.length) { tb.innerHTML = '<tr><td colspan="6" class="muted">' + (watching ? 'En attente du premier relevé (5 à 10 s)…' : 'Aucun relevé.') + '</td></tr>'; return; }
    var q = $('proc-q').value.trim().toLowerCase(), grouped = $('proc-group').checked;
    var list = data.list.filter(function (p) { return !q || (p[1] + ' ' + p[2] + ' ' + p[0]).toLowerCase().indexOf(q) >= 0; });
    function cmp(a, b) { var x = a[sortK], y = b[sortK]; if (typeof x === 'string') { x = x.toLowerCase(); y = String(y).toLowerCase(); } return (x < y ? -1 : x > y ? 1 : 0) * (sortDesc ? -1 : 1); }
    var tot = data.mem_total || 0, used = 0;
    data.list.forEach(function (p) { used += p[3]; });
    function line(p, cls, first, pidCell) {
      var pct = tot ? p[3] / tot * 100 : 0;
      return '<tr class="' + cls + '">' + first + '<td class="mono">' + pidCell + '</td><td>' + esc(p[2]) + '</td>'
        + '<td style="text-align:right" class="nowrap">' + fmt(p[3]) + '</td>'
        + '<td><div class="bar mini" title="' + pct.toFixed(1) + ' %"><span style="width:' + Math.min(100, pct).toFixed(1) + '%"></span><em>' + pct.toFixed(1) + ' %</em></div></td>'
        + '<td style="text-align:right">' + (p[4] < 0 ? '<span class="muted">…</span>' : p[4].toFixed(1) + ' %') + '</td></tr>';
    }
    var h = '';
    if (grouped) {
      // un programme = une ligne (mémoire et CPU additionnés) ; clic pour voir ses processus
      var g = {}, order = [];
      list.forEach(function (p) {
        var k = p[1].toLowerCase();
        if (!g[k]) { g[k] = { row: [0, p[1], {}, 0, -1, 0], items: [] }; order.push(k); }
        var r = g[k].row; r[2][p[2]] = 1; r[3] += p[3]; if (p[4] >= 0) r[4] = Math.max(r[4], 0) + p[4];
        g[k].items.push(p);
      });
      var groups = order.map(function (k) {
        var r = g[k].row; r[0] = g[k].items.length; r[2] = Object.keys(r[2]).filter(Boolean).join(', '); r[4] = r[4] < 0 ? -1 : Math.round(r[4] * 10) / 10;
        return { key: k, row: r, items: g[k].items.sort(cmp) };
      }).sort(function (a, b) { return cmp(a.row, b.row); });
      groups.slice(0, 300).forEach(function (x) {
        var n = x.items.length, isOpen = !!open[x.key];
        var first = '<td>' + (n > 1 ? '<a href="#" class="proc-tog" data-k="' + esc(x.key) + '">' + (isOpen ? '▾ ' : '▸ ') + esc(x.row[1]) + '</a> <span class="badge">×' + n + '</span>' : esc(x.row[1])) + '</td>';
        h += line(x.row, 'proc-grp', first, n > 1 ? '' : x.items[0][0]);
        if (isOpen && n > 1) x.items.forEach(function (p) { h += line(p, 'proc-sub', '<td style="padding-left:26px" class="muted">' + esc(p[1]) + '</td>', p[0]); });
      });
    } else {
      list.slice().sort(cmp).slice(0, 400).forEach(function (p) { h += line(p, '', '<td>' + esc(p[1]) + '</td>', p[0]); });
    }
    tb.innerHTML = h || '<tr><td colspan="6" class="muted">Aucun processus ne correspond.</td></tr>';
    var age = data.age == null ? '' : (data.age < 60 ? 'il y a ' + data.age + ' s' : 'il y a ' + Math.round(data.age / 60) + ' min');
    $('proc-info').textContent = data.list.length + ' processus · ' + fmt(used) + (tot ? ' sur ' + fmt(tot) : '') + ' · relevé ' + age + (watching ? ' · en direct' : '');
  }
  function load() {
    fetch('index.php?p=processes&id=' + id, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) { data = d; render(); });
  }
  function post(act) {
    var fd = new FormData(); fd.append('_csrf', csrf); fd.append('act', act);
    return fetch('index.php?p=processes&id=' + id, { method: 'POST', body: fd, credentials: 'same-origin' });
  }
  function tick() {
    if (!watching) return;
    if (Date.now() - lastExtend > 60000) { lastExtend = Date.now(); post('watch'); } // prolonge tant que la page est ouverte
    load();
    poll = setTimeout(tick, 5000);
  }
  function start() {
    watching = true; lastExtend = Date.now();
    post('watch').then(function () { tick(); });
    var b = $('proc-go'); if (b) { b.textContent = '■ Arrêter le direct'; b.classList.remove('primary'); }
  }
  function stop() {
    watching = false; clearTimeout(poll); post('stop');
    var b = $('proc-go'); if (b) { b.textContent = '▶ Afficher les processus en direct'; b.classList.add('primary'); }
    render();
  }
  var go = $('proc-go');
  if (go) go.addEventListener('click', function () { watching ? stop() : start(); });
  $('proc-q').addEventListener('input', render);
  $('proc-group').addEventListener('change', function () {
    try { localStorage.setItem('ov-proc-group', this.checked ? '1' : '0'); } catch (e) {}
    render();
  });
  $('proc-t').addEventListener('click', function (e) {
    var t = e.target.closest('.proc-tog'); if (!t) return;
    e.preventDefault(); var k = t.getAttribute('data-k'); open[k] = !open[k]; render();
  });
  [].forEach.call(document.querySelectorAll('#proc-t th[data-k]'), function (th) {
    th.addEventListener('click', function () {
      var k = +th.getAttribute('data-k');
      if (k === sortK) sortDesc = !sortDesc; else { sortK = k; sortDesc = (k === 3 || k === 4 || k === 0); }
      render();
    });
  });
  window.addEventListener('pagehide', function () { if (watching && navigator.sendBeacon) { var fd = new FormData(); fd.append('_csrf', csrf); fd.append('act', 'stop'); navigator.sendBeacon('index.php?p=processes&id=' + id, fd); } });
  load(); // dernier relevé connu
})();
</script>
<script>
(function () {
  var C = window.ParcCharts, id = <?= $id ?>, range = '24h', custom = null, timer = null, liveUntil = 0;
  var BLUE = '#2a78d6', ORANGE = '#eb6834';
  var csrf = <?= json_encode(csrf_token()) ?>;
  function $(i) { return document.getElementById(i); }
  function tab() { return document.getElementById('tab-mon').classList.contains('on'); }
  function query() { return custom ? 'from=' + custom[0] + '&to=' + custom[1] : 'range=' + range; }
  function fmtDate(ts) { return new Date(ts * 1000).toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }); }
  function setRangeButtons() { document.querySelectorAll('[data-range]').forEach(function (x) { x.classList.toggle('on', !custom && x.dataset.range === range); }); }
  function load() {
    $('csv').href = 'index.php?p=metrics&id=' + id + '&format=csv&' + query();
    fetch('index.php?p=metrics&id=' + id + '&' + query(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(draw);
  }
  function zoom(a, b) { custom = [a, b]; setRangeButtons(); $('zoom-reset').style.display = ''; load(); }
  function draw(d) {
    var n = d.now, st = d.stats;
    var bands = (d.alerts || []).map(function (a) { return { from: a.from, to: a.to, label: a.label }; });
    var base = { from: d.from, to: d.to, gap: d.gap, bands: bands, onZoom: zoom };
    var dayData = d.source === 'hourly';
    $('t-avail').textContent = st.points ? st.availability + ' %' : '—';
    $('t-cpu').textContent = n.cpu != null ? Math.round(n.cpu) + ' %' : '—';
    $('t-cpu2').textContent = st.cpu_avg != null ? 'moy. ' + st.cpu_avg + ' % · pic ' + Math.round(st.cpu_max) + ' %' : '';
    $('t-mem').textContent = n.mem != null ? Math.round(n.mem) + ' %' : '—';
    $('t-mem2').textContent = (n.mem_total ? C.bytes(n.mem_used) + ' / ' + C.bytes(n.mem_total) + ' · ' : '') + (st.mem_avg != null ? 'moy. ' + st.mem_avg + ' %' : '');
    $('t-net').textContent = n.rx != null ? C.rate(n.rx) + ' / ' + C.rate(n.tx) : '—';
    $('t-net2').textContent = st.points ? 'échangé : ↓ ' + C.bytes(st.rx_total) + ' · ↑ ' + C.bytes(st.tx_total) : '';
    $('t-disk').textContent = n.disk != null ? Math.round(n.disk) + ' %' : '—';
    $('t-disk2').textContent = st.disk_max != null ? 'max. sur la période : ' + Math.round(st.disk_max) + ' %' : '';
    $('mon-src').textContent = 'Du ' + fmtDate(d.from) + ' au ' + fmtDate(d.to) + ' — '
      + (dayData ? 'agrégats horaires (moyenne et pic par ' + (d.bucket >= 86400 ? 'jour' : d.bucket / 3600 + ' h') + ')' : 'mesures détaillées' + (d.bucket > 1 ? ' (regroupées par ' + d.bucket / 60 + ' min)' : ''))
      + '. Glissez sur un graphique pour zoomer.';
    if (tab()) {
      C.LineChart($('c-cpu'), Object.assign({ series: [{ name: 'Moyenne', color: BLUE, points: d.cpu, area: true }, { name: 'Pic', color: BLUE, points: d.cpu_max, dash: true }], max: 100, format: C.pct }, base));
      C.LineChart($('c-mem'), Object.assign({ series: [{ name: 'Moyenne', color: BLUE, points: d.mem, area: true,
        detail: n.mem_total ? function (p) { return Math.round(p[1]) + ' % · ' + C.bytes(p[1] / 100 * n.mem_total); } : null }, { name: 'Pic', color: BLUE, points: d.mem_max, dash: true }], max: 100, format: C.pct }, base));
      C.LineChart($('c-net'), Object.assign({ series: [{ name: 'Réception', color: BLUE, points: d.rx }, { name: 'Émission', color: ORANGE, points: d.tx }], format: C.rate }, base));
      C.LineChart($('c-disk'), Object.assign({ series: [{ name: 'Disque', color: BLUE, points: d.disk }], max: 100, format: C.pct }, base));
    }
    var tb = document.querySelector('#vols tbody'); tb.innerHTML = '';
    (n.volumes || []).forEach(function (v) {
      var used = v.size ? 100 - v.free * 100 / v.size : 0, cls = used >= 90 ? 'crit' : used >= 80 ? 'warn' : 'ok';
      var tr = document.createElement('tr');
      tr.innerHTML = '<td class="mono"></td><td></td><td>' + C.bytes(v.size) + '</td><td>' + C.bytes(v.free) + '</td><td><div class="bar ' + cls + '"><span style="width:' + used.toFixed(1) + '%"></span><em>' + Math.round(used) + '%</em></div></td>';
      tr.children[0].textContent = v.mount; tr.children[1].textContent = v.fs || '';
      tb.appendChild(tr);
    });
    if (!n.volumes || !n.volumes.length) tb.innerHTML = '<tr><td colspan="5" class="muted">Volumes non transmis.</td></tr>';
    var al = $('mon-alerts');
    al.innerHTML = d.alerts.length ? '' : '<span class="muted">Aucune alerte sur cette période.</span>';
    d.alerts.forEach(function (a) {
      var div = document.createElement('div'); div.className = 'mon-alert';
      div.textContent = '⚠ ' + fmtDate(a.from) + ' → ' + (a.to >= d.to - 60 ? 'en cours' : fmtDate(a.to)) + ' — ' + a.label;
      div.addEventListener('click', function () { var pad = Math.max(1800, (a.to - a.from) / 4); zoom(Math.round(a.from - pad), Math.round(Math.min(d.to, a.to + pad))); });
      al.appendChild(div);
    });
    liveUntil = d.live_until;
    var live = liveUntil * 1000 > Date.now(), lb = $('live');
    if (lb) { lb.classList.toggle('primary', live); lb.textContent = live ? '● Temps réel actif — arrêter' : '● Temps réel (5 s)'; }
    $('mon-upd').textContent = (d.online ? 'Mis à jour ' : 'Hors ligne · dernière mesure ') + new Date(n.last_seen * 1000).toLocaleTimeString('fr-FR');
    clearTimeout(timer);
    if (!custom) timer = setTimeout(load, live ? 5000 : 60000);
  }
  document.querySelectorAll('[data-range]').forEach(function (b) {
    b.addEventListener('click', function () { range = b.dataset.range; custom = null; $('zoom-reset').style.display = 'none'; setRangeButtons(); load(); });
  });
  $('zoom-reset').addEventListener('click', function () { custom = null; $('zoom-reset').style.display = 'none'; setRangeButtons(); load(); });
  $('d-apply').addEventListener('click', function () {
    var f = $('d-from').value, t = $('d-to').value;
    if (!f) return;
    var a = Math.floor(new Date(f + 'T00:00:00').getTime() / 1000), b = t ? Math.floor(new Date(t + 'T23:59:59').getTime() / 1000) : Math.floor(Date.now() / 1000);
    zoom(a, Math.min(b, Math.floor(Date.now() / 1000)));
  });
  var lb = $('live');
  if (lb) lb.addEventListener('click', function () {
    var fd = new FormData(); fd.append('_csrf', csrf); fd.append('act', 'live');
    if (liveUntil * 1000 > Date.now()) fd.append('stop', '1');
    else { range = '1h'; custom = null; setRangeButtons(); }
    fetch('index.php?p=metrics&id=' + id, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function () { setTimeout(load, 300); });
  });
  document.querySelector('[data-tab=mon]').addEventListener('click', function () { setTimeout(load, 30); });
  var rz; window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { if (tab()) load(); }, 300); });
  load();
})();
</script>
<?php layout_footer();
