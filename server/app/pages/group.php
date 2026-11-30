<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
$id = (int)($_GET['id'] ?? 0);
$g = row('SELECT * FROM pc_groups WHERE id = ?', [$id]);
if (!$g) { flash('Groupe introuvable.', 'err'); redirect(url('groups')); }
$self = url('group', ['id' => $id]);
$canRules = $g['source'] === 'local' && !$g['is_all'];

/** Règles postées par le formulaire */
function posted_rules(): array
{
    $rules = [];
    $fields = (array)($_POST['rf'] ?? []);
    foreach ($fields as $i => $f) {
        $v = trim((string)($_POST['rv'][$i] ?? ''));
        if (!isset(RULE_FIELDS[$f]) || $v === '') continue;
        $rules[] = ['field' => $f, 'value' => mb_substr($v, 0, 500), 'not' => !empty($_POST['rn'][$i])];
    }
    return $rules;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $act = post('act');
    $tab = '';
    switch ($act) {
        case 'preview': // aperçu des règles (JSON)
            header('Content-Type: application/json; charset=utf-8');
            $ids = rule_matching_agents(posted_rules(), post('match') === 'any' ? 'any' : 'all');
            $names = $ids ? array_column(rows('SELECT hostname FROM agents WHERE id IN (' . in_ph($ids) . ') ORDER BY hostname', $ids), 'hostname') : [];
            echo json_encode(['count' => count($ids), 'names' => array_slice($names, 0, 60)]);
            exit;
        case 'save_rules':
            if (!$canRules) break;
            $rules = posted_rules();
            db_update('pc_groups', ['rules' => $rules ? json_encode($rules, JSON_UNESCAPED_UNICODE) : null,
                'rules_match' => post('match') === 'any' ? 'any' : 'all'], 'id = ?', [$id]);
            $n = recompute_rule_groups($id);
            $count = (int)val("SELECT COUNT(*) FROM group_members WHERE group_id = ? AND source = 'rule'", [$id]);
            flash($rules ? "Règles enregistrées : $count poste(s) correspondent ($n changement(s)). L'appartenance est recalculée en continu."
                : 'Règles supprimées : le groupe redevient manuel.');
            $tab = '#members';
            break;
        case 'edit':
            if (post('name') !== '') db_update('pc_groups', ['name' => post('name'), 'description' => post('description')], 'id = ?', [$id]);
            if ($canRules && isset($_POST['parent_id'])) {
                $parent = (int)post('parent_id');
                $valid = !$parent || ($parent !== $id && !in_array($parent, group_descendants($id), true)
                    && val("SELECT 1 FROM pc_groups WHERE id = ? AND source = 'local' AND is_all = 0", [$parent]));
                if ($valid) db_update('pc_groups', ['parent_id' => $parent ?: null], 'id = ?', [$id]);
                else flash('Groupe parent invalide (un groupe ne peut pas être rangé dans un de ses sous-groupes).', 'err');
            }
            flash('Groupe mis à jour.');
            $tab = '#props';
            break;
        case 'add_members':
            if ($g['is_all']) break;
            $n = 0;
            foreach ((array)($_POST['agents'] ?? []) as $aid) { group_add_member($id, (int)$aid); $n++; }
            flash("$n poste(s) ajouté(s).");
            $tab = '#members';
            break;
        case 'remove_members':
            $n = 0;
            foreach ((array)($_POST['ids'] ?? []) as $aid) { group_remove_member($id, (int)$aid, 'manual'); $n++; }
            flash("$n poste(s) retiré(s) (seules les appartenances manuelles sont retirées).");
            $tab = '#members';
            break;
        case 'assign':
            $pid = (int)post('package_id');
            $action = post('action') === 'uninstall' ? 'uninstall' : 'install';
            if (!val('SELECT 1 FROM packages WHERE id = ?', [$pid])) break;
            assign_package($id, $pid, $action, post('timing'));
            flash('Logiciel affecté : les postes l\'appliqueront à leur prochain contact.');
            $tab = '#software';
            break;
        case 'unassign':
            q('DELETE FROM group_packages WHERE group_id = ? AND package_id = ?', [$id, (int)post('package_id')]);
            flash('Affectation retirée (les logiciels déjà installés restent en place).');
            $tab = '#software';
            break;
        case 'retry':
            $pid = (int)post('package_id');
            $members = group_member_ids($g);
            if ($members) q("DELETE FROM package_state WHERE package_id = ? AND status = 'failed' AND agent_id IN (" . in_ph($members) . ')', array_merge([$pid], $members));
            flash('Les postes en échec retenteront le déploiement.');
            $tab = '#software';
            break;
        case 'bulk':
            $type = post('bulk');
            $members = group_member_ids($g);
            $agents = $members ? rows('SELECT id, platform, last_seen FROM agents WHERE id IN (' . in_ph($members) . ')', $members) : [];
            if (post('online_only') === '1') $agents = array_filter($agents, 'is_online');
            $n = $skip = 0;
            $pkg = in_array($type, ['install', 'uninstall'], true) ? row('SELECT * FROM packages WHERE id = ?', [(int)post('package_id')]) : null;
            foreach ($agents as $a) {
                switch ($type) {
                    case 'inventory': case 'reboot': case 'shutdown':
                        create_task((int)$a['id'], $type); $n++; break;
                    case 'script':
                        $shell = $a['platform'] === 'windows' ? post('shell_win', 'powershell') : post('shell_unix', 'sh');
                        $script = (string)($_POST[$a['platform'] === 'windows' ? 'script_win' : 'script_unix'] ?? '');
                        if (trim($script) === '') { $skip++; break; }
                        create_task((int)$a['id'], 'script', ['shell' => $shell, 'script' => $script, 'timeout' => 600]); $n++; break;
                    case 'install': case 'uninstall':
                        if (!$pkg || $pkg['platform'] !== $a['platform']) { $skip++; break; }
                        create_task((int)$a['id'], 'package', ['action' => $type], (int)$pkg['id']); $n++; break;
                }
            }
            flash("$n tâche(s) programmée(s)" . ($skip ? ", $skip poste(s) ignoré(s) (plateforme ou script manquant)" : '') . '.');
            $tab = '#actions';
            break;
        case 'delete':
            if ($g['is_all']) break;
            group_delete($id);
            audit('group.delete', $g['name']);
            flash('Groupe supprimé.');
            redirect(url('groups'));
    }
    audit('group.' . $act, $g['name']);
    redirect($self . $tab);
}

// ---- données ------------------------------------------------------------------------
$memberIds = group_member_ids($g);
$members = $memberIds ? rows('SELECT id, hostname, platform, os_name, ip, logged_user, last_seen FROM agents WHERE id IN (' . in_ph($memberIds) . ') ORDER BY hostname', $memberIds) : [];
$srcByAgent = [];
foreach (rows('SELECT agent_id, source FROM group_members WHERE group_id = ?', [$id]) as $r) $srcByAgent[(int)$r['agent_id']][] = $r['source'];
$assigned = rows('SELECT gp.action, gp.timing, p.* FROM group_packages gp JOIN packages p ON p.id = gp.package_id WHERE gp.group_id = ? ORDER BY p.platform, p.name', [$id]);
$allPkgs = rows('SELECT id, name, version, platform FROM packages ORDER BY platform, name');
$others = $g['is_all'] ? [] : rows('SELECT id, hostname, platform, ip, os_name FROM agents ' . ($memberIds ? 'WHERE id NOT IN (' . in_ph($memberIds) . ')' : '') . ' ORDER BY hostname', $memberIds);
$stats = group_stats()[$id];
$rules = group_rules($g);
$knownOUs = rows("SELECT ad_dn, name FROM pc_groups WHERE source = 'ad_ou' ORDER BY name");

// états de déploiement des membres pour les logiciels du groupe
$states = [];
if ($memberIds && $assigned) {
    $pids = array_column($assigned, 'id');
    foreach (rows('SELECT agent_id, package_id, status, action FROM package_state WHERE agent_id IN (' . in_ph($memberIds) . ') AND package_id IN (' . in_ph($pids) . ')',
        array_merge($memberIds, $pids)) as $s) $states[(int)$s['agent_id']][(int)$s['package_id']] = $s;
}
$byPkg = [];
foreach ($assigned as $p) {
    $c = ['targets' => 0, 'ok' => 0, 'failed' => []];
    foreach ($members as $m) {
        if ($m['platform'] !== $p['platform']) continue;
        $c['targets']++;
        $s = $states[(int)$m['id']][(int)$p['id']] ?? null;
        if ($s && $s['action'] === $p['action']) {
            if ($s['status'] === 'failed') $c['failed'][] = $m;
            else $c['ok']++;
        }
    }
    $byPkg[$p['id']] = $c;
}

$typeLabel = $g['is_all'] ? 'Automatique' : ($g['source'] === 'ad_ou' ? 'OU Active Directory' : ($g['source'] === 'ad_group' ? 'Groupe AD' : ($rules ? 'Dynamique' : 'Manuel')));
layout_header($g['name'], 'groups');
$crumbs = '';
foreach (array_reverse(group_ancestors($id)) as $anc) {
    $crumbs .= '<a href="' . url('group', ['id' => $anc]) . '" class="muted" style="font-weight:normal">' . h((string)val('SELECT name FROM pc_groups WHERE id = ?', [$anc])) . ' /</a> ';
}
page_title('<a href="' . url('groups') . '" class="muted" style="font-weight:normal">Groupes /</a> ' . $crumbs . h($g['name']) . ' <span class="badge info">' . $typeLabel . '</span>',
    '<a class="btn" href="' . url('agents', ['group' => $g['is_all'] ? 0 : $id]) . '">Voir dans la liste des postes</a>');
?>
<?php if ($g['ad_dn']): ?><p class="small muted mono" style="margin-top:-8px"><?= h($g['ad_dn']) ?></p><?php endif; ?>

<div class="grid g4" style="margin-bottom:16px">
  <div class="kpi"><span>Postes</span><b><?= $stats['n'] ?></b><small class="muted"><?= $stats['online'] ?> en ligne</small></div>
  <div class="kpi"><span>Logiciels affectés</span><b><?= $stats['pkgs'] ?></b></div>
  <div class="kpi <?= $stats['targets'] && $stats['ok'] === $stats['targets'] ? 'ok' : '' ?>"><span>Conformité</span>
    <b><?= $stats['targets'] ? floor($stats['ok'] * 100 / $stats['targets']) . ' %' : '—' ?></b><small class="muted"><?= $stats['ok'] ?> / <?= $stats['targets'] ?> déploiements</small></div>
  <div class="kpi <?= $stats['failed'] ? 'crit' : '' ?>"><span>Échecs</span><b><?= $stats['failed'] ?></b></div>
</div>

<div class="tabs">
  <a href="#" data-tab="members">Postes (<?= count($members) ?>)</a>
  <a href="#" data-tab="software">Logiciels (<?= count($assigned) ?>)</a>
  <?php if ($canRules): ?><a href="#" data-tab="rules">Règles<?= $rules ? ' (' . count($rules) . ')' : '' ?></a><?php endif; ?>
  <?php if (can('tech')): ?><a href="#" data-tab="actions">Actions sur le groupe</a><?php endif; ?>
  <a href="#" data-tab="props">Propriétés</a>
</div>

<!-- Postes -->
<div class="tab" id="tab-members">
<div class="grid" style="grid-template-columns:minmax(0,1fr) <?= $g['is_all'] ? '' : '340px' ?>;align-items:start">
  <div class="card">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="remove_members">
    <div class="filters"><input data-filter="#mtable" placeholder="Filtrer les postes…" style="min-width:240px">
      <?php if ($rules): ?><span class="small muted">Les postes « Règle automatique » entrent et sortent seuls.</span><?php endif; ?></div>
    <div class="tbl-wrap" style="max-height:620px"><table id="mtable"><thead><tr>
      <?php if (can('tech') && !$g['is_all']): ?><th><input type="checkbox" data-checkall="ids[]"></th><?php endif; ?>
      <th>Poste</th><th>OS</th><th>IP</th><th>Utilisateur</th><th>Origine</th><th>Logiciels du groupe</th><th>Vu</th></tr></thead><tbody>
    <?php foreach ($members as $m):
        $srcs = $srcByAgent[(int)$m['id']] ?? [$g['is_all'] ? 'auto' : 'sub'];
        $t = $ok = $ko = 0;
        foreach ($assigned as $p) {
            if ($p['platform'] !== $m['platform']) continue;
            $t++;
            $s = $states[(int)$m['id']][(int)$p['id']] ?? null;
            if ($s && $s['action'] === $p['action']) { if ($s['status'] === 'failed') $ko++; else $ok++; }
        } ?>
      <tr>
        <?php if (can('tech') && !$g['is_all']): ?><td><?= in_array('manual', $srcs, true) ? '<input type="checkbox" name="ids[]" value="' . $m['id'] . '">' : '' ?></td><?php endif; ?>
        <td style="white-space:nowrap"><span class="dot <?= is_online($m) ? 'on' : '' ?>"></span><a href="<?= url('agent', ['id' => $m['id']]) ?>"><b><?= h($m['hostname']) ?></b></a></td>
        <td><?= platform_badge($m['platform']) ?></td><td class="mono small"><?= h($m['ip']) ?></td><td class="small"><?= h($m['logged_user']) ?></td>
        <td class="small"><?= h(implode(', ', array_map(fn($s) => $s === 'auto' ? 'Automatique' : (MEMBER_SOURCES[$s] ?? $s), array_unique($srcs)))) ?></td>
        <td class="small"><?php if (!$t): ?><span class="muted">—</span><?php else: ?>
          <a href="<?= url('agent', ['id' => $m['id']]) ?>#deploy"><?= $ok ?>/<?= $t ?> conformes</a><?= $ko ? ' <span class="badge crit">' . $ko . ' échec</span>' : '' ?><?php endif; ?></td>
        <td class="small muted" style="white-space:nowrap"><?= fmt_ago($m['last_seen'] ? (int)$m['last_seen'] : null) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$members): ?><tr><td colspan="8" class="muted" style="padding:24px;text-align:center">Aucun poste dans ce groupe<?= $canRules ? ' — ajoutez-en à droite, ou définissez des règles.' : '.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if (can('tech') && !$g['is_all'] && $members): ?><p><button class="sm danger">Retirer les postes cochés</button></p><?php endif; ?>
    </form>
  </div>

  <?php if (can('tech') && !$g['is_all']): ?>
  <div class="card">
    <h2>Ajouter des postes</h2>
    <?php if (!$others): ?><p class="muted small">Tous les postes sont déjà membres.</p><?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="add_members">
      <input data-filter="#addtable" placeholder="Rechercher (nom, IP, OS)…" class="w100" style="margin-bottom:8px">
      <div class="tbl-wrap" style="max-height:420px;border:1px solid var(--line);border-radius:6px">
      <table id="addtable"><tbody>
      <?php foreach ($others as $o): ?><tr><td style="width:24px"><input type="checkbox" name="agents[]" value="<?= $o['id'] ?>" id="ag<?= $o['id'] ?>"></td>
        <td><label for="ag<?= $o['id'] ?>" style="margin:0;font-weight:normal;cursor:pointer"><b><?= h($o['hostname']) ?></b>
        <span class="small muted"><?= h($o['ip']) ?> · <?= h(PLATFORMS[$o['platform']] ?? '') ?></span></label></td></tr><?php endforeach; ?>
      </tbody></table></div>
      <p><button class="primary">Ajouter la sélection</button></p>
    </form>
    <?php endif; ?>
    <?php if ($g['source'] !== 'local'): ?><p class="help">Les ajouts manuels complètent les membres issus de l'AD.</p><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
</div>

<!-- Logiciels -->
<div class="tab" id="tab-software"><div class="card">
  <?php if (!$assigned): ?><p class="muted">Aucun logiciel affecté. Chaque poste du groupe installera (ou désinstallera) automatiquement les logiciels ajoutés ici, et les réinstallera s'ils sont supprimés.</p><?php else: ?>
  <table><thead><tr><th>Logiciel</th><th>Plateforme</th><th>État souhaité</th><th>Postes concernés</th><th style="width:22%">Conformité</th><th>Échecs</th><th></th></tr></thead><tbody>
  <?php foreach ($assigned as $p): $c = $byPkg[$p['id']]; ?>
    <tr><td><a href="<?= url('package', ['id' => $p['id']]) ?>"><b><?= h($p['name']) ?></b></a> <span class="muted"><?= h($p['version']) ?></span></td>
      <td><?= platform_badge($p['platform']) ?></td>
      <td><?= $p['action'] === 'install' ? '<span class="badge ok">Installé</span>' : '<span class="badge warn">Désinstallé</span>' ?> <?= timing_badge($p['timing']) ?></td>
      <td class="num"><?= $c['targets'] ?></td>
      <td><?= $c['targets'] ? compliance_bar($c['ok'] * 100 / $c['targets'], $c['ok'] . ' / ' . $c['targets']) : '<span class="muted small">aucun poste ' . h(PLATFORMS[$p['platform']]) . '</span>' ?></td>
      <td class="small"><?php if ($c['failed']): ?>
        <?= implode(', ', array_map(fn($m) => '<a href="' . url('agent', ['id' => $m['id']]) . '#deploy">' . h($m['hostname']) . '</a>', array_slice($c['failed'], 0, 5))) ?><?= count($c['failed']) > 5 ? '…' : '' ?>
        <?php if (can('tech')): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="retry"><input type="hidden" name="package_id" value="<?= $p['id'] ?>"><button class="sm">Retenter</button></form><?php endif; ?>
      <?php else: ?><span class="muted">—</span><?php endif; ?></td>
      <td><?php if (can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="unassign"><input type="hidden" name="package_id" value="<?= $p['id'] ?>"><button class="sm danger">Retirer</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table><?php endif; ?>
  <?php if (can('tech')): ?>
  <form method="post" class="form-row" style="margin-top:14px"><?= csrf_field() ?><input type="hidden" name="act" value="assign">
    <div><label>Logiciel du catalogue</label><select name="package_id" class="w100" required>
      <?php foreach ($allPkgs as $p): ?><option value="<?= $p['id'] ?>">[<?= PLATFORMS[$p['platform']] ?>] <?= h($p['name'] . ' ' . $p['version']) ?></option><?php endforeach; ?></select></div>
    <div style="flex:0 0 180px"><label>État souhaité</label><select name="action" class="w100"><option value="install">Installé</option><option value="uninstall">Désinstallé</option></select></div>
    <div style="flex:0 0 220px"><label>Quand</label><?= timing_select() ?></div>
    <div style="flex:0 0 auto"><button class="primary">Affecter au groupe</button></div>
  </form>
  <p class="help">Logiciel absent du catalogue ? <a href="<?= url('package_new') ?>">Ajoutez-le</a> (catalogue rapide, installeur, winget…) en choisissant directement ce groupe.</p>
  <?php endif; ?>
</div></div>

<?php if ($canRules): ?>
<!-- Règles -->
<div class="tab" id="tab-rules"><div class="card">
  <p class="muted">Les postes qui remplissent les conditions entrent automatiquement dans le groupe, et en sortent dès qu'ils ne les remplissent plus (recalcul chaque minute). Vous pouvez en plus ajouter des postes à la main.</p>
  <form method="post" id="rulesform"><?= csrf_field() ?><input type="hidden" name="act" value="save_rules">
    <p>Le poste doit remplir
      <select name="match"><option value="all" <?= ($g['rules_match'] ?: 'all') === 'all' ? 'selected' : '' ?>>toutes les conditions</option>
        <option value="any" <?= $g['rules_match'] === 'any' ? 'selected' : '' ?>>au moins une condition</option></select></p>
    <div id="rules"></div>
    <p><button type="button" id="addrule" class="sm">＋ Ajouter une condition</button></p>
    <div id="preview" class="flash info" style="display:none"></div>
    <div class="actions"><button class="primary">Enregistrer les règles</button><button type="button" id="dopreview">Aperçu</button></div>
  </form>
</div></div>
<template id="ruletpl">
  <div class="form-row rule" style="margin-bottom:8px;align-items:center">
    <div style="flex:0 0 220px"><select name="rf[]" class="w100 rf"><?php foreach (RULE_FIELDS as $k => [$l]): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div style="flex:0 0 110px;min-width:0" class="small muted op"></div>
    <div class="rvwrap"></div>
    <div style="flex:0 0 auto;min-width:0"><label class="inline" style="margin:0"><input type="checkbox" class="rn" value="1"> sauf</label></div>
    <div style="flex:0 0 auto;min-width:0"><button type="button" class="sm danger rm" title="Supprimer la condition">✕</button></div>
    <div class="help hlp" style="flex-basis:100%;margin:-4px 0 0 350px"></div>
  </div>
</template>
<script>
(function () {
  var FIELDS = <?= json_encode(array_map(fn($f) => $f[1], RULE_FIELDS), JSON_UNESCAPED_UNICODE) ?>;
  var HELP = <?= json_encode(RULE_HELP, JSON_UNESCAPED_UNICODE) ?>;
  var OUS = <?= json_encode(array_map(fn($o) => [$o['ad_dn'], $o['name']], $knownOUs), JSON_UNESCAPED_UNICODE) ?>;
  var RULES = <?= json_encode($rules, JSON_UNESCAPED_UNICODE) ?>;
  var box = document.getElementById('rules'), tpl = document.getElementById('ruletpl');
  function input(field, value) {
    var el;
    if (field === 'platform') {
      el = document.createElement('select');
      [['windows', 'Windows'], ['linux', 'Linux'], ['macos', 'macOS']].forEach(function (o) { var op = new Option(o[1], o[0]); el.add(op); });
    } else if (field === 'ou' && OUS.length) {
      el = document.createElement('select');
      OUS.forEach(function (o) { el.add(new Option(o[1], o[0])); });
    } else {
      el = document.createElement('input');
      el.placeholder = HELP[field] || '';
    }
    el.name = 'rv[]'; el.className = 'w100';
    if (value) el.value = value;
    return el;
  }
  function renumber() {
    box.querySelectorAll('.rule').forEach(function (r, i) {
      r.querySelector('.rn').name = 'rn[' + i + ']';
      r.querySelector('.rf').name = 'rf[' + i + ']';
      r.querySelector('[name^="rv"]').name = 'rv[' + i + ']';
    });
  }
  function add(rule) {
    var n = tpl.content.firstElementChild.cloneNode(true);
    var sel = n.querySelector('.rf'), wrap = n.querySelector('.rvwrap');
    function refresh(val) {
      wrap.innerHTML = ''; wrap.appendChild(input(sel.value, val));
      n.querySelector('.op').textContent = FIELDS[sel.value];
      n.querySelector('.hlp').textContent = HELP[sel.value] || '';
    }
    if (rule) { sel.value = rule.field; n.querySelector('.rn').checked = !!rule.not; }
    sel.addEventListener('change', function () { refresh(''); });
    n.querySelector('.rm').addEventListener('click', function () { n.remove(); renumber(); });
    refresh(rule ? rule.value : '');
    box.appendChild(n); renumber();
  }
  (RULES.length ? RULES : [null]).forEach(add);
  document.getElementById('addrule').addEventListener('click', function () { add(null); });
  document.getElementById('dopreview').addEventListener('click', function () {
    var fd = new FormData(document.getElementById('rulesform')); fd.set('act', 'preview');
    fetch(location.pathname + location.search, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      var p = document.getElementById('preview'); p.style.display = '';
      p.textContent = d.count + ' poste(s) correspondent' + (d.names.length ? ' : ' + d.names.join(', ') + (d.count > d.names.length ? '…' : '') : '.');
    });
  });
})();
</script>
<?php endif; ?>

<?php if (can('tech')): ?>
<!-- Actions -->
<div class="tab" id="tab-actions"><div class="card" style="max-width:900px">
  <p class="muted">Action ponctuelle sur tous les postes du groupe (<?= count($members) ?>). Pour une installation durable, préférez l'onglet Logiciels.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="bulk">
    <div class="form-row">
      <div style="flex:0 0 260px"><label>Action</label><select name="bulk" id="gbulk" class="w100">
        <option value="inventory">Rafraîchir l'inventaire</option><option value="script">Exécuter un script</option>
        <option value="install">Installer un logiciel maintenant</option><option value="uninstall">Désinstaller un logiciel maintenant</option>
        <option value="reboot">Redémarrer</option><option value="shutdown">Éteindre</option></select></div>
      <div data-dep="gbulk" data-show="install,uninstall"><label>Logiciel</label><select name="package_id" class="w100">
        <?php foreach ($allPkgs as $p): ?><option value="<?= $p['id'] ?>">[<?= PLATFORMS[$p['platform']] ?>] <?= h($p['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <div data-dep="gbulk" data-show="script">
      <div class="form-row"><div><label>Script pour les postes Windows</label>
        <div style="margin-bottom:6px"><?= script_picker('g-script-win', 'g-shell-win', 'windows') ?></div>
        <select name="shell_win" id="g-shell-win" style="margin-bottom:6px"><option value="powershell">PowerShell</option><option value="cmd">cmd</option></select>
        <textarea name="script_win" id="g-script-win" class="mono" rows="8" placeholder="Get-Service | Where Status -eq Stopped"></textarea></div>
      <div><label>Script pour les postes Linux / macOS</label>
        <div style="margin-bottom:6px"><?= script_picker('g-script-unix', 'g-shell-unix', 'unix') ?></div>
        <select name="shell_unix" id="g-shell-unix" style="margin-bottom:6px"><option value="sh">sh</option><option value="bash">bash</option></select>
        <textarea name="script_unix" id="g-script-unix" class="mono" rows="8" placeholder="df -h; uptime"></textarea></div></div>
    </div>
    <label class="inline"><input type="checkbox" name="online_only" value="1"> Seulement les postes actuellement en ligne</label>
    <p><button class="primary" data-confirm="Lancer l'action sur les postes du groupe ?">Lancer</button></p>
  </form>
  <p class="help">Les résultats s'affichent dans <a href="<?= url('tasks') ?>">Tâches</a>.</p>
</div></div>
<?php endif; ?>

<!-- Propriétés -->
<div class="tab" id="tab-props"><div class="card" style="max-width:620px">
  <?php if (can('tech')): ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="edit">
    <label>Nom</label><input name="name" class="w100" value="<?= h($g['name']) ?>">
    <label>Description</label><input name="description" class="w100" value="<?= h($g['description']) ?>">
    <?php if ($canRules): $forbidden = array_merge([$id], group_descendants($id)); ?>
    <label>Ranger dans le groupe</label>
    <select name="parent_id" class="w100"><option value="0">— Premier niveau —</option>
      <?php foreach (rows("SELECT id, name FROM pc_groups WHERE source = 'local' AND is_all = 0 ORDER BY name") as $pg): if (in_array((int)$pg['id'], $forbidden, true)) continue; ?>
        <option value="<?= $pg['id'] ?>" <?= (int)$g['parent_id'] === (int)$pg['id'] ? 'selected' : '' ?>><?= h($pg['name']) ?></option><?php endforeach; ?>
    </select>
    <div class="help">Un poste d'un sous-groupe reçoit aussi les logiciels de ses groupes parents. Vous pouvez aussi glisser le groupe dans l'explorateur.</div>
    <?php endif; ?>
    <p><button>Enregistrer</button></p>
  </form>
  <?php if (!$g['is_all']): ?>
  <form method="post" style="margin-top:20px"><?= csrf_field() ?><input type="hidden" name="act" value="delete">
    <button class="danger sm" data-confirm="Supprimer ce groupe et ses affectations de logiciels ? (les logiciels restent installés)">Supprimer le groupe</button>
    <?php if ($g['source'] === 'ad_ou'): ?><span class="help">Il sera recréé si un poste remonte encore cette OU.</span><?php endif; ?></form>
  <?php endif; ?>
  <?php else: ?><p class="muted">Lecture seule.</p><?php endif; ?>
</div></div>
<?php layout_footer();
