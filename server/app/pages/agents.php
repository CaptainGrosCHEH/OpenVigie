<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// ---- actions groupées --------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $ids = array_map('intval', (array)($_POST['ids'] ?? []));
    $act = post('bulk');
    if (!$ids) {
        flash('Aucun poste sélectionné.', 'err');
        back(url('agents'));
    }
    $agents = rows('SELECT id, hostname, platform FROM agents WHERE id IN (' . in_ph($ids) . ')', $ids);
    $n = 0;
    $skip = 0;
    switch ($act) {
        case 'uninstall_agent':
            require_role('admin');
            foreach ($agents as $a) { create_task((int)$a['id'], 'uninstall_agent', ['forget' => post('forget') === '1']); $n++; }
            break;
        case 'inventory':
        case 'reboot':
        case 'shutdown':
            foreach ($agents as $a) { create_task((int)$a['id'], $act); $n++; }
            break;
        case 'script':
            $shell = post('shell');
            $script = (string)($_POST['script'] ?? '');
            if (trim($script) === '') { flash('Script vide.', 'err'); back(url('agents')); }
            foreach ($agents as $a) {
                $ok = $a['platform'] === 'windows' ? in_array($shell, ['powershell', 'cmd'], true) : in_array($shell, ['sh', 'bash'], true);
                if (!$ok) { $skip++; continue; }
                create_task((int)$a['id'], 'script', ['shell' => $shell, 'script' => $script, 'timeout' => (int)post('timeout', '600')]);
                $n++;
            }
            break;
        case 'install':
        case 'uninstall':
            $pkg = row('SELECT * FROM packages WHERE id = ?', [(int)post('package_id')]);
            if (!$pkg) { flash('Paquet introuvable.', 'err'); back(url('agents')); }
            foreach ($agents as $a) {
                if ($a['platform'] !== $pkg['platform']) { $skip++; continue; }
                create_task((int)$a['id'], 'package', ['action' => $act], (int)$pkg['id']);
                $n++;
            }
            break;
        case 'add_group':
        case 'remove_group':
            $gid = (int)post('group_id');
            $g = row('SELECT * FROM pc_groups WHERE id = ? AND is_all = 0', [$gid]);
            if (!$g) { flash('Groupe invalide.', 'err'); back(url('agents')); }
            foreach ($agents as $a) {
                $act === 'add_group' ? group_add_member($gid, (int)$a['id']) : group_remove_member($gid, (int)$a['id']);
                $n++;
            }
            break;
        case 'offline':
            set_offline_minutes(array_map('intval', array_column($agents, 'id')), post('offline_minutes', 'default'));
            $n = count($agents);
            break;
        case 'delete':
            require_role('admin');
            foreach ($agents as $a) { delete_agent((int)$a['id']); $n++; }
            break;
        default:
            flash('Action inconnue.', 'err');
            back(url('agents'));
    }
    audit('agents.bulk.' . $act, implode(', ', array_column($agents, 'hostname')));
    flash("$n poste(s) traité(s)" . ($skip ? ", $skip ignoré(s) (plateforme incompatible)" : '') . '.');
    back(url('agents'));
}

// ---- filtres -------------------------------------------------------------
$f = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'os' => (string)($_GET['os'] ?? ''),
    'group' => (int)($_GET['group'] ?? 0),
    'state' => (string)($_GET['state'] ?? ''),
];
$where = ['1=1'];
$args = [];
if ($f['q'] !== '') {
    $where[] = '(lower(a.hostname) LIKE ? OR a.ip LIKE ? OR lower(a.logged_user) LIKE ? OR a.rustdesk_id LIKE ? OR lower(a.os_name) LIKE ?)';
    $like = '%' . strtolower($f['q']) . '%';
    array_push($args, $like, $like, $like, $like, $like);
}
if (isset(PLATFORMS[$f['os']])) { $where[] = 'a.platform = ?'; $args[] = $f['os']; }
if ($f['group']) {
    $g = row('SELECT * FROM pc_groups WHERE id = ?', [$f['group']]);
    if ($g && !$g['is_all']) { $where[] = 'a.id IN (SELECT agent_id FROM group_members WHERE group_id = ?)'; $args[] = $f['group']; }
}
$since = time() - online_seconds();
if ($f['state'] === 'online') { $where[] = 'a.last_seen >= ?'; $args[] = $since; }
if ($f['state'] === 'offline') { $where[] = '(a.last_seen IS NULL OR a.last_seen < ?)'; $args[] = $since; }
if ($f['state'] === 'alert') $where[] = 'a.id IN (SELECT agent_id FROM alerts WHERE resolved_at IS NULL)';
// points d'attention du tableau de bord
if ($f['state'] === 'noinv') $where[] = 'a.inventory_at IS NULL';
if ($f['state'] === 'nord') $where[] = "(a.rustdesk_id IS NULL OR a.rustdesk_id = '')";
if ($f['state'] === 'outdated' && ($lv = agent_latest_version()) !== '') { $where[] = '(a.agent_version IS NULL OR a.agent_version <> ?)'; $args[] = $lv; }

// tri et pagination côté serveur (parcs de plusieurs milliers de postes)
$sorts = ['hostname' => 'a.hostname', 'os' => 'a.os_name', 'ip' => 'a.ip', 'user' => 'a.logged_user', 'cpu' => 'a.cpu_pct',
    'mem' => 'a.mem_pct', 'disk' => 'a.disk_pct', 'net' => 'a.net_rx', 'seen' => 'a.last_seen', 'agent' => 'a.agent_version'];
$sort = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'hostname';
$dir = ($_GET['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';
$per = (int)($_GET['per'] ?? 100);
if (!in_array($per, [50, 100, 250, 500, 1000], true)) $per = 100;
$pageNo = max(1, (int)($_GET['n'] ?? 1));
$total = (int)val('SELECT COUNT(*) FROM agents a WHERE ' . implode(' AND ', $where), $args);
$pages = max(1, (int)ceil($total / $per));
$pageNo = min($pageNo, $pages);
$agents = rows('SELECT a.id, a.hostname, a.platform, a.os_name, a.os_version, a.ip, a.logged_user, a.cpu_pct, a.mem_pct,
       a.disk_pct, a.net_rx, a.net_tx, a.last_seen, a.offline_minutes, a.rustdesk_id, a.agent_version, COALESCE(al.n, 0) alerts
       FROM agents a LEFT JOIN (SELECT agent_id, COUNT(*) n FROM alerts WHERE resolved_at IS NULL GROUP BY agent_id) al ON al.agent_id = a.id
       WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $sorts[$sort] . ' ' . $dir . ', a.hostname
       LIMIT ' . $per . ' OFFSET ' . (($pageNo - 1) * $per), $args);
$qs = fn(array $over) => url('agents', array_merge(array_filter($f + ['sort' => $sort, 'dir' => strtolower($dir), 'per' => $per]), $over));
$th = function (string $key, string $label) use ($sort, $dir, $qs): string {
    $on = $sort === $key;
    return '<th><a class="sortlink' . ($on ? ' on' : '') . '" href="' . h($qs(['sort' => $key, 'dir' => $on && $dir === 'ASC' ? 'desc' : 'asc', 'n' => 1])) . '">'
        . h($label) . ($on ? ($dir === 'ASC' ? ' ▲' : ' ▼') : '') . '</a></th>';
};
$groups = rows('SELECT id, name, source, is_all FROM pc_groups ORDER BY is_all DESC, name');
$packages = rows('SELECT id, name, version, platform FROM packages ORDER BY platform, name');

layout_header('Postes', 'agents');
page_title('Postes <span class="badge">' . $total . '</span>',
    '<a class="btn" href="' . url('export', ['what' => 'agents']) . '">Exporter CSV</a>');
?>
<form class="filters" method="get">
  <input type="hidden" name="p" value="agents">
  <input name="q" placeholder="Nom, IP, utilisateur, ID RustDesk…" value="<?= h($f['q']) ?>" style="min-width:260px">
  <select name="os"><option value="">Tous les OS</option>
    <?php foreach (PLATFORMS as $k => $l): ?><option value="<?= $k ?>" <?= $f['os'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
  </select>
  <select name="group"><option value="0">Tous les groupes</option>
    <?php foreach ($groups as $g): if ($g['is_all']) continue; ?>
      <option value="<?= $g['id'] ?>" <?= $f['group'] == $g['id'] ? 'selected' : '' ?>><?= h($g['name']) ?><?= $g['source'] !== 'local' ? ' (' . GROUP_SOURCES[$g['source']] . ')' : '' ?></option>
    <?php endforeach; ?>
  </select>
  <select name="state">
    <option value="">Tous états</option>
    <option value="online" <?= $f['state'] === 'online' ? 'selected' : '' ?>>En ligne</option>
    <option value="offline" <?= $f['state'] === 'offline' ? 'selected' : '' ?>>Hors ligne</option>
    <option value="alert" <?= $f['state'] === 'alert' ? 'selected' : '' ?>>Avec alertes</option>
    <option value="outdated" <?= $f['state'] === 'outdated' ? 'selected' : '' ?>>Agent pas à jour</option>
    <option value="noinv" <?= $f['state'] === 'noinv' ? 'selected' : '' ?>>Sans inventaire</option>
    <option value="nord" <?= $f['state'] === 'nord' ? 'selected' : '' ?>>Sans prise en main RustDesk</option>
  </select>
  <button>Filtrer</button>
  <?php if (array_filter($f)): ?><a href="<?= url('agents') ?>">Réinitialiser</a><?php endif; ?>
</form>

<form method="post"><?= csrf_field() ?>
<div class="card tbl-wrap" style="padding:6px 8px">
<table>
  <thead><tr>
    <th><input type="checkbox" data-checkall="ids[]"></th><?= $th('hostname', 'Poste') . $th('os', 'OS') . $th('ip', 'IP') . $th('user', 'Utilisateur')
      . $th('cpu', 'CPU') . $th('mem', 'RAM') . $th('disk', 'Disque') . $th('net', 'Réseau ↓/↑') . $th('seen', 'Vu') . $th('agent', 'Agent') ?><th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($agents as $a): $on = is_online($a); ?>
    <tr>
      <td><input type="checkbox" name="ids[]" value="<?= $a['id'] ?>"></td>
      <td><span class="dot <?= $on ? 'on' : '' ?>"></span><a href="<?= url('agent', ['id' => $a['id']]) ?>"><b><?= h($a['hostname']) ?></b></a>
        <?php if ($a['alerts']): ?> <span class="badge crit" title="Alertes ouvertes">⚠ <?= (int)$a['alerts'] ?></span><?php endif; ?>
        <?php if ($a['offline_minutes'] !== null): ?> <span class="small muted" title="Alerte hors ligne propre à ce poste"><?= (int)$a['offline_minutes'] === 0 ? '🔕' : '⏱ ' . h(offline_label((int)$a['offline_minutes'])) ?></span><?php endif; ?></td>
      <td><?= platform_badge($a['platform']) ?> <span class="small muted"><?= h($a['os_name']) ?></span></td>
      <td class="mono"><?= h($a['ip']) ?></td>
      <td class="small"><?= h($a['logged_user']) ?></td>
      <td><?= $on ? pct_bar($a['cpu_pct']) : '' ?></td>
      <td><?= $on ? pct_bar($a['mem_pct']) : '' ?></td>
      <td><?= pct_bar($a['disk_pct']) ?></td>
      <td class="small" style="white-space:nowrap"><?= $on && $a['net_rx'] !== null ? fmt_rate($a['net_rx']) . '<br><span class="muted">' . fmt_rate($a['net_tx']) . '</span>' : '' ?></td>
      <td class="small muted" style="white-space:nowrap"><?= fmt_ago($a['last_seen'] ? (int)$a['last_seen'] : null) ?></td>
      <td class="small muted" style="white-space:nowrap"><?= agent_version_cell($a['agent_version']) ?></td>
      <td><?php if ($a['rustdesk_id']): ?><a class="btn sm rd" href="<?= url('rustdesk', ['id' => $a['id']]) ?>" title="ID <?= h($a['rustdesk_id']) ?>">RustDesk</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$agents): ?><tr><td colspan="12" class="muted">Aucun poste.</td></tr><?php endif; ?>
  </tbody>
</table>
<?php if ($pages > 1 || $total > 50): ?>
<div class="pager">
  <span class="muted small"><?= ($pageNo - 1) * $per + 1 ?>–<?= min($total, $pageNo * $per) ?> sur <?= $total ?></span>
  <?php if ($pageNo > 1): ?><a class="btn sm" href="<?= h($qs(['n' => 1])) ?>">«</a><a class="btn sm" href="<?= h($qs(['n' => $pageNo - 1])) ?>">‹ Précédent</a><?php endif; ?>
  <span class="small">Page <?= $pageNo ?> / <?= $pages ?></span>
  <?php if ($pageNo < $pages): ?><a class="btn sm" href="<?= h($qs(['n' => $pageNo + 1])) ?>">Suivant ›</a><a class="btn sm" href="<?= h($qs(['n' => $pages])) ?>">»</a><?php endif; ?>
  <span class="small muted" style="margin-left:auto">Par page :</span>
  <?php foreach ([50, 100, 250, 500, 1000] as $pp): ?><a class="btn sm <?= $pp === $per ? 'primary' : '' ?>" href="<?= h($qs(['per' => $pp, 'n' => 1])) ?>"><?= $pp ?></a><?php endforeach; ?>
</div>
<?php endif; ?>
</div>

<?php if (can('tech') && $agents): ?>
<div class="bulk">
  <div class="form-row">
    <div style="flex:0 0 230px"><label>Action sur la sélection</label>
      <select name="bulk" id="bulk" class="w100">
        <option value="inventory">Rafraîchir l'inventaire</option>
        <option value="install">Installer un logiciel</option>
        <option value="uninstall">Désinstaller un logiciel</option>
        <option value="script">Exécuter un script</option>
        <option value="add_group">Ajouter au groupe</option>
        <option value="remove_group">Retirer du groupe</option>
        <option value="reboot">Redémarrer</option>
        <option value="shutdown">Éteindre</option>
        <option value="offline">Régler l'alerte « hors ligne »</option>
        <?php if (can('admin')): ?><option value="uninstall_agent">Désinstaller l'agent OpenVigie</option><option value="delete">Supprimer du parc</option><?php endif; ?>
      </select></div>
    <div data-dep="bulk" data-show="install,uninstall"><label>Logiciel</label>
      <select name="package_id" class="w100">
        <?php foreach ($packages as $p): ?><option value="<?= $p['id'] ?>">[<?= PLATFORMS[$p['platform']] ?>] <?= h($p['name'] . ' ' . $p['version']) ?></option><?php endforeach; ?>
      </select></div>
    <div data-dep="bulk" data-show="uninstall_agent" style="flex:0 0 380px"><label>&nbsp;</label><label class="inline"><input type="checkbox" name="forget" value="1" checked> Retirer ensuite les postes de la console</label></div>
    <div data-dep="bulk" data-show="offline" style="flex:0 0 240px"><label>Prévenir si hors ligne</label><?= str_replace('<select ', '<select class="w100" ', offline_select('offline_minutes', null)) ?></div>
    <div data-dep="bulk" data-show="add_group,remove_group"><label>Groupe</label>
      <select name="group_id" class="w100">
        <?php foreach ($groups as $g): if ($g['is_all']) continue; ?><option value="<?= $g['id'] ?>"><?= h($g['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div data-dep="bulk" data-show="script" style="flex:0 0 160px"><label>Interpréteur</label>
      <select name="shell" id="bulk-shell" class="w100"><option value="powershell">PowerShell (Win)</option><option value="cmd">cmd (Win)</option>
        <option value="sh">sh (Linux/Mac)</option><option value="bash">bash (Linux/Mac)</option></select></div>
    <div data-dep="bulk" data-show="script" style="flex:0 0 120px"><label>Délai max (s)</label>
      <input name="timeout" type="number" value="600" min="10" class="w100"></div>
    <div style="flex:0 0 auto"><button class="primary" data-confirm="Lancer l'action sur les postes sélectionnés ?">Appliquer</button></div>
  </div>
  <div data-dep="bulk" data-show="script"><label>Bibliothèque <small class="muted">(le script ne s'exécute que sur les postes compatibles avec l'interpréteur)</small></label>
    <div style="max-width:520px;margin-bottom:6px"><?= script_picker('bulk-script', 'bulk-shell') ?></div>
    <label>Script</label><textarea name="script" id="bulk-script" class="mono" rows="8" placeholder="Get-Service | Where Status -eq Stopped"></textarea></div>
</div>
<?php endif; ?>
</form>
<?php layout_footer();
