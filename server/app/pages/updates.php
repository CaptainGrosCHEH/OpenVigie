<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Vue d'ensemble des mises à jour de logiciels du parc

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $user = current_user()['username'];
    switch (post('act')) {
        case 'update_pkg':
            $pkg = row('SELECT * FROM packages WHERE id = ?', [(int)post('package_id')]);
            if ($pkg) {
                $n = queue_package_update($pkg, null, $user);
                audit('package.update_now', $pkg['name'] . " → $n poste(s)");
                flash($n ? "Mise à jour de « {$pkg['name']} » lancée sur $n poste(s)." : 'Aucun poste à mettre à jour.', $n ? 'ok' : 'info');
            }
            break;
        case 'update_ref':
            $ref = post('ref');
            $n = 0;
            foreach (rows('SELECT DISTINCT a.id, a.platform, u.source, u.name FROM software_updates u JOIN agents a ON a.id = u.agent_id WHERE u.ref = ?', [$ref]) as $a) {
                $cmd = update_one_script($a['platform'], (string)$a['source'], $ref);
                if (!$cmd) continue;
                create_task((int)$a['id'], 'script', ['shell' => $cmd[0], 'script' => $cmd[1], 'timeout' => 3600, 'name' => 'Mise à jour de ' . $a['name']]);
                $n++;
            }
            audit('updates.ref', "$ref → $n poste(s)");
            flash($n ? "Mise à jour de « $ref » lancée sur $n poste(s)." : 'Aucun poste concerné.', $n ? 'ok' : 'info');
            break;
        case 'update_all':
            $ids = array_map('intval', (array)($_POST['ids'] ?? []));
            $n = $m = 0;
            foreach ($ids ? rows('SELECT id, platform FROM agents WHERE id IN (' . in_ph($ids) . ')', $ids) : [] as $a) {
                if ($k = update_everything($a)) { $n++; $m += $k; }
            }
            audit('updates.all', "$n poste(s)");
            flash($n ? "Mises à jour lancées sur $n poste(s) ($m logiciel(s))." : 'Rien à mettre à jour.', $n ? 'ok' : 'info');
            break;
        case 'ignore_ref':
            update_ignore_add(post('ref'));
            audit('updates.ignore', post('ref'));
            flash('« ' . post('ref') . ' » ne sera plus proposé à la mise à jour (liste modifiable dans Réglages › Mises à jour).');
            break;
    }
    back(url('updates'));
}

$q = trim((string)($_GET['q'] ?? ''));
$weekAgo = time() - 7 * 86400;
$nAgentsAny = (int)val('SELECT COUNT(*) FROM agents WHERE updates_count > 0');
$nIgnored = count(update_ignored());
$nChecked = (int)val('SELECT COUNT(*) FROM agents WHERE updates_at IS NOT NULL');
$nManaged = (int)val('SELECT COUNT(*) FROM package_updates');
$nManagedAgents = (int)val('SELECT COUNT(DISTINCT agent_id) FROM package_updates');
$done7 = (int)val("SELECT COUNT(*) FROM tasks WHERE type = 'update' AND status = 'success' AND done_at >= ?", [$weekAgo]);
$fail7 = (int)val("SELECT COUNT(*) FROM tasks WHERE type = 'update' AND status = 'failed' AND done_at >= ?", [$weekAgo]);

$managed = rows('SELECT p.id, p.name, p.platform, p.kind, p.version, p.ref, p.auto_update, COUNT(*) n, MAX(u.available) available,
    SUM(CASE WHEN u.failures > 0 THEN 1 ELSE 0 END) nfail
    FROM package_updates u JOIN packages p ON p.id = u.package_id GROUP BY p.id, p.name, p.platform, p.kind, p.version, p.ref, p.auto_update ORDER BY n DESC');
$catalogRefs = array_flip(array_map('strtolower', array_filter(array_column(rows('SELECT ref FROM packages'), 'ref'))));
$args = [];
$where = '';
if ($q !== '') { $where = 'WHERE lower(u.name) LIKE ? OR lower(u.ref) LIKE ?'; $args = ['%' . strtolower($q) . '%', '%' . strtolower($q) . '%']; }
$scope = update_scope();
$all = rows("SELECT u.ref, MAX(u.name) name, MAX(u.source) source, MAX(u.available) available, COUNT(DISTINCT u.agent_id) n, MAX(a.platform) platform
    FROM software_updates u JOIN agents a ON a.id = u.agent_id $where GROUP BY u.ref ORDER BY n DESC, name LIMIT 300", $args);
$all = visible_sw_updates($all);
$late = rows('SELECT id, hostname, platform, updates_count, updates_at, last_seen FROM agents WHERE updates_count > 0 ORDER BY updates_count DESC LIMIT 15');
$history = rows("SELECT t.*, a.hostname, p.name pkg FROM tasks t JOIN agents a ON a.id = t.agent_id LEFT JOIN packages p ON p.id = t.package_id
    WHERE t.type = 'update' OR (t.type = 'script' AND t.payload LIKE ?) ORDER BY t.id DESC LIMIT 25", ['%"name":"%ettre à jour%']);
$since = time() - online_seconds();

layout_header('Mises à jour', 'updates');
page_title('Mises à jour des logiciels', can('admin') ? '<a class="btn" href="' . url('settings') . '#updates">⚙ Mode et horaires</a>' : '');
?>
<div class="flash info">🕒 Les logiciels marqués « Maintenir à jour » sont mis à jour automatiquement <b><?= h(update_mode_label()) ?></b>.
  Recherche des nouvelles versions toutes les <?= update_config()['check_hours'] ?> h sur chaque poste.</div>

<div class="kpis">
  <div class="kpi"><span>Logiciels du catalogue en retard</span><b class="<?= $nManaged ? 'warn' : 'ok' ?>"><?= $nManaged ?></b><small class="muted">sur <?= $nManagedAgents ?> poste(s)</small></div>
  <div class="kpi"><span>Postes avec des mises à jour</span><b><?= $nAgentsAny ?></b><small class="muted"><?= update_scope() === 'all' ? 'tous logiciels confondus' : 'logiciels du catalogue' ?> · <?= $nChecked ?> poste(s) analysé(s)</small></div>
  <div class="kpi"><span>Installées (7 jours)</span><b class="ok"><?= $done7 ?></b><small class="muted">mises à jour automatiques ou manuelles</small></div>
  <a class="kpi" href="<?= url('tasks', ['type' => 'update', 'status' => 'failed']) ?>"><span>Échecs (7 jours)</span><b class="<?= $fail7 ? 'crit' : 'ok' ?>"><?= $fail7 ?></b><small class="muted"><?= $fail7 ? 'voir le détail' : 'aucun' ?></small></a>
</div>

<div class="card">
  <h2>Logiciels du catalogue</h2>
  <?php if (!$managed): ?><p>✓ Tous les logiciels déployés depuis le catalogue sont à jour<?= $nChecked ? '' : ' (aucun poste n\'a encore été analysé)' ?>.</p>
  <?php else: ?>
  <table><thead><tr><th>Logiciel</th><th>Système</th><th class="num">Postes à mettre à jour</th><th>Version disponible</th><th>Automatique</th><th></th></tr></thead><tbody>
  <?php foreach ($managed as $m): ?>
    <tr><td><a href="<?= url('package', ['id' => $m['id']]) ?>"><b><?= h($m['name']) ?></b></a></td><td><?= platform_badge($m['platform']) ?></td>
      <td class="num"><b><?= (int)$m['n'] ?></b><?= $m['nfail'] ? ' <span class="badge crit">' . (int)$m['nfail'] . ' échec(s)</span>' : '' ?></td>
      <td class="mono small"><?= h($m['available'] ?: '—') ?></td>
      <td><?= $m['auto_update'] ? '<span class="badge ok">oui</span>' : '<span class="badge">non</span>' ?></td>
      <td><?php if (can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_pkg"><input type="hidden" name="package_id" value="<?= $m['id'] ?>">
        <button class="sm primary" data-confirm="Mettre à jour « <?= h($m['name']) ?> » maintenant sur <?= (int)$m['n'] ?> poste(s) ?">⟳ Mettre à jour maintenant</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</div>

<div class="grid g2">
  <?php if ($scope !== 'all'): ?>
  <div class="card">
    <h2>Logiciels installés hors OpenVigie</h2>
    <p>Seuls les logiciels <b>déployés depuis le catalogue</b> sont suivis et mis à jour. Les logiciels installés par Windows, par l'utilisateur
      ou fournis avec le système (Edge, WebView2, pilotes…) sont laissés à leur propre mécanisme de mise à jour.</p>
    <p class="small muted">Pour les suivre aussi : <a href="<?= url('settings') ?>#updates">Réglages › Mises à jour › Périmètre</a>. Pour qu'un de ces logiciels
      soit maintenu à jour par OpenVigie, ajoutez-le au catalogue (même identifiant winget) et déployez-le.</p>
  </div>
  <?php else: ?>
  <div class="card">
    <div class="card-head"><h2>Logiciels hors catalogue</h2>
      <form method="get"><input type="hidden" name="p" value="updates"><input type="search" name="q" value="<?= h($q) ?>" placeholder="Filtrer…"></form></div>
    <p class="small muted" style="margin-top:0">Logiciels des postes installés hors OpenVigie (winget sous Windows, apt/dnf sous Linux, Homebrew sous macOS).
      <?= $nIgnored ?> logiciel(s) ignoré(s) — <a href="<?= url('settings') ?>#updates">gérer la liste</a>.</p>
    <?php if (!$all): ?><p class="muted"><?= $nChecked ? 'Aucune mise à jour disponible.' : 'Aucun poste n\'a encore été analysé.' ?></p><?php else: ?>
    <div class="tbl-wrap" style="max-height:520px"><table><thead><tr><th>Logiciel</th><th>Version</th><th class="num">Postes</th><th></th></tr></thead><tbody>
    <?php foreach ($all as $u): ?>
      <tr><td><b><?= h($u['name'] ?: $u['ref']) ?></b><div class="small muted mono"><?= h($u['ref']) ?> · <?= h($u['source']) ?></div></td>
        <td class="mono small"><?= h($u['available']) ?></td><td class="num"><?= (int)$u['n'] ?></td>
        <td style="white-space:nowrap"><?php if (can('tech')): ?>
          <?php if (update_one_script((string)$u['platform'], (string)$u['source'], (string)$u['ref'])): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="update_ref"><input type="hidden" name="ref" value="<?= h($u['ref']) ?>">
            <button class="sm" data-confirm="Mettre à jour <?= h($u['name'] ?: $u['ref']) ?> sur <?= (int)$u['n'] ?> poste(s) maintenant ?">⟳ Mettre à jour</button></form><?php endif; ?>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="act" value="ignore_ref"><input type="hidden" name="ref" value="<?= h($u['ref']) ?>">
            <button class="sm" title="Ne plus proposer ce logiciel">Ignorer</button></form>
        <?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="card">
    <h2>Postes les plus en retard</h2>
    <?php if (!$late): ?><p class="muted">Aucun.</p><?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_all">
    <table><thead><tr><?php if (can('tech')): ?><th><input type="checkbox" onclick="this.closest('table').querySelectorAll('tbody input').forEach(c => c.checked = this.checked)"></th><?php endif; ?><th>Poste</th><th class="num">Mises à jour</th><th>Analysé</th></tr></thead><tbody>
    <?php foreach ($late as $a): ?>
      <tr><?php if (can('tech')): ?><td><input type="checkbox" name="ids[]" value="<?= $a['id'] ?>"></td><?php endif; ?>
        <td><span class="dot <?= (int)$a['last_seen'] >= $since ? 'on' : '' ?>"></span><a href="<?= url('agent', ['id' => $a['id']]) ?>#sw"><?= h($a['hostname']) ?></a> <?= platform_badge($a['platform']) ?></td>
        <td class="num"><b><?= (int)$a['updates_count'] ?></b></td><td class="small muted"><?= fmt_ago((int)$a['updates_at']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php if (can('tech')): ?><p><button class="sm" data-confirm="Installer toutes les mises à jour disponibles sur les postes cochés, maintenant ?">⟳ Tout mettre à jour sur la sélection</button></p><?php endif; ?>
    </form>
    <?php endif; ?>

    <h2 style="margin-top:18px">Historique récent</h2>
    <?php if (!$history): ?><p class="muted">Aucune mise à jour pour l'instant.</p><?php else: ?>
    <ul class="feed">
      <?php foreach ($history as $t): $pl = json_decode((string)$t['payload'], true) ?: []; ?>
        <li class="<?= $t['status'] === 'failed' ? 'crit' : '' ?>"><i>⟳</i><div><a href="<?= url('agent', ['id' => $t['agent_id']]) ?>"><b><?= h($t['hostname']) ?></b></a> —
          <?= h($t['pkg'] ?: ($pl['name'] ?? 'mise à jour')) ?> <?= status_badge($t['status']) ?>
          <small class="muted"><?= fmt_ago((int)($t['done_at'] ?: $t['created_at'])) ?> · <?= h((string)$t['created_by']) ?></small></div></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>
<?php layout_footer();
