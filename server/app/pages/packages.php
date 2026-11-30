<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Catalogue de logiciels : cartes par catégorie, état réel (inventaire), conformité, déploiement rapide vers un groupe

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $pid = (int)post('package_id');
    $gid = (int)post('group_id');
    $pkg = row('SELECT * FROM packages WHERE id = ?', [$pid]);
    if ($pkg && post('act') === 'assign' && val('SELECT 1 FROM pc_groups WHERE id = ?', [$gid])) {
        $action = post('action') === 'uninstall' ? 'uninstall' : 'install';
        assign_package($gid, $pid, $action, post('timing'));
        audit('package.assign', $pkg['name'] . " → groupe #$gid ($action)");
        flash('« ' . $pkg['name'] . ' » ' . ($action === 'install' ? 'sera installé' : 'sera désinstallé') . ' sur les postes du groupe « '
            . val('SELECT name FROM pc_groups WHERE id = ?', [$gid]) . ' » ' . (deploy_timing(post('timing')) === 'shutdown' ? 'à leur prochain arrêt ou redémarrage.' : 'à leur prochain contact.'));
    }
    if ($pkg && post('act') === 'update_now') {
        $n = queue_package_update($pkg, null, current_user()['username']);
        audit('package.update_now', $pkg['name'] . " → $n poste(s)");
        flash($n ? "Mise à jour de « {$pkg['name']} » lancée sur $n poste(s)." : 'Aucun poste à mettre à jour.', $n ? 'ok' : 'info');
    }
    if ($pkg && post('act') === 'auto_update' && package_updatable($pkg) === null) {
        db_update('packages', ['auto_update' => post('on') === '1' ? 1 : 0], 'id = ?', [$pid]);
    }
    if ($pkg && post('act') === 'category' && isset(PACKAGE_CATEGORIES[post('category')])) {
        db_update('packages', ['category' => post('category')], 'id = ?', [$pid]);
    }
    back(url('packages'));
}

$pf = (string)($_GET['pf'] ?? '');
$cat = (string)($_GET['cat'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$sort = in_array($_GET['sort'] ?? '', ['name', 'installed', 'failed', 'recent'], true) ? $_GET['sort'] : 'name';
$view = ($_GET['view'] ?? '') === 'list' ? 'list' : 'cards';

$pkgs = rows('SELECT p.*,
    (SELECT COUNT(*) FROM group_packages gp WHERE gp.package_id = p.id) ngroups,
    (SELECT COUNT(*) FROM package_state s WHERE s.package_id = p.id) nstate,
    (SELECT COUNT(*) FROM package_state s WHERE s.package_id = p.id AND s.status IN (\'installed\',\'absent\')) nok,
    (SELECT COUNT(*) FROM package_state s WHERE s.package_id = p.id AND s.status = \'failed\') nko,
    (SELECT COUNT(*) FROM package_updates u WHERE u.package_id = p.id) nupd
    FROM packages p ORDER BY p.name');

// Postes sur lesquels le logiciel est réellement présent (d'après l'inventaire logiciel)
$swNames = rows('SELECT lower(s.name) n, a.platform pf, COUNT(DISTINCT s.agent_id) c FROM software s JOIN agents a ON a.id = s.agent_id GROUP BY lower(s.name), a.platform');
$platformCount = array_column(rows('SELECT platform, COUNT(*) n FROM agents GROUP BY platform'), 'n', 'platform');
$catalogNames = [];
foreach (QUICK_CATALOG as $c) foreach ([$c[1], $c[2], $c[3]] as $ref) if ($ref !== '') $catalogNames[$ref] = $c[4];
foreach ($pkgs as &$p) {
    $needle = strtolower(trim($p['detect_type'] === 'software' && $p['detect_value'] !== '' ? $p['detect_value'] : ($catalogNames[(string)$p['ref']] ?? $p['name'])));
    $match = [];
    $count = 0;
    foreach ($swNames as $s) if ($needle !== '' && $s['pf'] === $p['platform'] && str_contains($s['n'], $needle)) { $match[] = $s['n']; $count = (int)$s['c']; }
    if (count($match) > 1) $count = (int)val('SELECT COUNT(DISTINCT s.agent_id) FROM software s JOIN agents a ON a.id = s.agent_id WHERE a.platform = ? AND lower(s.name) IN (' . in_ph($match) . ')', array_merge([$p['platform']], $match));
    $p['ninstalled'] = $count;
    $p['category'] = $p['category'] ?: guess_category($p['name']);
}
unset($p);

$counts = ['' => count($pkgs)];
foreach ($pkgs as $p) $counts[$p['category']] = ($counts[$p['category']] ?? 0) + 1;
$list = array_filter($pkgs, fn($p) => (!isset(PLATFORMS[$pf]) || $p['platform'] === $pf) && ($cat === '' || $p['category'] === $cat)
    && ($q === '' || mb_stripos($p['name'] . ' ' . $p['description'] . ' ' . $p['ref'], $q) !== false));
usort($list, match ($sort) {
    'installed' => fn($a, $b) => $b['ninstalled'] <=> $a['ninstalled'],
    'failed' => fn($a, $b) => [$b['nko'], $a['name']] <=> [$a['nko'], $b['name']],
    'recent' => fn($a, $b) => $b['created_at'] <=> $a['created_at'],
    default => fn($a, $b) => strcasecmp($a['name'], $b['name']),
});
$groups = rows('SELECT id, name, is_all FROM pc_groups ORDER BY is_all DESC, name');
$signOn = signing_enabled();
$keep = array_filter(['pf' => $pf, 'cat' => $cat, 'q' => $q, 'sort' => $sort !== 'name' ? $sort : '', 'view' => $view !== 'cards' ? $view : '']);
$link = fn(array $over) => url('packages', array_filter($over + $keep, fn($v) => $v !== ''));
$tot = array_reduce($pkgs, fn($c, $p) => [$c[0] + $p['nok'], $c[1] + $p['nko'], $c[2] + $p['nstate']], [0, 0, 0]);

layout_header('Logiciels', 'packages');
page_title('Catalogue de logiciels <span class="badge">' . count($pkgs) . '</span>',
    can('tech') ? '<a class="btn primary" href="' . url('package_new') . '">＋ Ajouter des logiciels</a>' : '');
?>
<?php if ($pkgs): ?>
<div class="kpis cat-kpis">
  <div class="kpi"><span>Logiciels au catalogue</span><b><?= count($pkgs) ?></b><small class="muted"><?= count(array_filter($pkgs, fn($p) => $p['ngroups'])) ?> déployé(s) sur au moins un groupe</small></div>
  <div class="kpi"><span>Conformité globale</span><b><?= $tot[2] ? floor($tot[0] * 100 / $tot[2]) : 100 ?> %</b><?= compliance_bar($tot[2] ? $tot[0] * 100 / $tot[2] : 100) ?></div>
  <a class="kpi" href="<?= $link(['sort' => 'failed']) ?>"><span>Échecs de déploiement</span><b class="<?= $tot[1] ? 'crit' : 'ok' ?>"><?= $tot[1] ?></b><small class="muted"><?= $tot[1] ? 'cliquez pour les voir en premier' : 'aucun' ?></small></a>
</div>
<?php endif; ?>

<div class="cat-bar">
  <form method="get" class="cat-search"><input type="hidden" name="p" value="packages">
    <?php foreach (array_diff_key($keep, ['q' => 1]) as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="Rechercher dans le catalogue…"></form>
  <div class="seg">
    <a class="<?= $pf === '' ? 'on' : '' ?>" href="<?= $link(['pf' => '']) ?>">Tous</a>
    <?php foreach (PLATFORMS as $k => $l): ?><a class="<?= $pf === $k ? 'on' : '' ?>" href="<?= $link(['pf' => $k]) ?>"><?= $l ?></a><?php endforeach; ?>
  </div>
  <select onchange="location.href=this.value">
    <?php foreach (['name' => 'Trier par nom', 'installed' => 'Les plus installés', 'failed' => 'Échecs d\'abord', 'recent' => 'Ajoutés récemment'] as $k => $l): ?>
      <option value="<?= h($link(['sort' => $k === 'name' ? '' : $k])) ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
  </select>
  <div class="seg">
    <a class="<?= $view === 'cards' ? 'on' : '' ?>" href="<?= $link(['view' => '']) ?>" title="Cartes">▦</a>
    <a class="<?= $view === 'list' ? 'on' : '' ?>" href="<?= $link(['view' => 'list']) ?>" title="Liste">☰</a>
  </div>
</div>
<div class="chips">
  <a class="chip <?= $cat === '' ? 'on' : '' ?>" href="<?= $link(['cat' => '']) ?>">Toutes <b><?= $counts[''] ?></b></a>
  <?php foreach (PACKAGE_CATEGORIES as $k => [$l, $i]): if (empty($counts[$k])) continue; ?>
    <a class="chip <?= $cat === $k ? 'on' : '' ?>" href="<?= $link(['cat' => $k]) ?>"><?= $i ?> <?= h($l) ?> <b><?= $counts[$k] ?></b></a>
  <?php endforeach; ?>
</div>

<?php if (!$pkgs): ?>
  <div class="card empty-cat">
    <div style="font-size:42px">📦</div>
    <h2>Votre catalogue est vide</h2>
    <p class="muted">Ajoutez en quelques clics les logiciels courants (Firefox, 7-Zip, LibreOffice, VLC…) depuis le catalogue rapide,<br>ou envoyez vos propres installeurs MSI / EXE.</p>
    <?php if (can('tech')): ?><p><a class="btn primary" href="<?= url('package_new') ?>">Parcourir le catalogue rapide</a></p><?php endif; ?>
  </div>
<?php elseif (!$list): ?>
  <div class="card"><p class="muted">Aucun logiciel ne correspond à ces filtres.</p></div>
<?php elseif ($view === 'cards'): ?>
  <div class="pkg-grid">
  <?php foreach ($list as $p): $pct = $p['nstate'] ? $p['nok'] * 100 / $p['nstate'] : null; [$cl, $ci] = PACKAGE_CATEGORIES[$p['category']] ?? PACKAGE_CATEGORIES['autre']; ?>
    <div class="pkg-card">
      <a class="pkg-top" href="<?= url('package', ['id' => $p['id']]) ?>">
        <span class="pkg-ico c-<?= h($p['category']) ?>"><?= $ci ?></span>
        <span class="pkg-name"><b><?= h($p['name']) ?></b><small class="muted"><?= h($p['version'] ?: 'dernière version') ?> · <?= h(PACKAGE_KINDS[$p['kind'] ?? 'custom'] ?? $p['kind']) ?></small></span>
        <?= platform_badge($p['platform']) ?>
      </a>
      <p class="pkg-desc muted"><?= h($p['description'] ?: $cl) ?></p>
      <div class="pkg-stats">
        <span title="Postes où le logiciel figure dans l'inventaire"><b><?= $p['ninstalled'] ?></b> installé<?= $p['ninstalled'] > 1 ? 's' : '' ?>
          <small class="muted">/ <?= (int)($platformCount[$p['platform']] ?? 0) ?></small></span>
        <span title="Groupes sur lesquels le logiciel est déployé"><b><?= (int)$p['ngroups'] ?></b> groupe<?= $p['ngroups'] > 1 ? 's' : '' ?></span>
        <?php if (can('tech') && package_updatable($p) === null): ?><form method="post" class="switch-form pkg-auto"><?= csrf_field() ?><input type="hidden" name="act" value="auto_update"><input type="hidden" name="package_id" value="<?= $p['id'] ?>"><input type="hidden" name="on" value="<?= $p['auto_update'] ? '0' : '1' ?>">
          <button class="switch <?= $p['auto_update'] ? 'on' : '' ?>" title="Maintenir à jour automatiquement"><i></i> Auto</button></form><?php endif; ?>
      </div>
      <?php if ($signOn && !package_signed($p)): ?><div class="pkg-badges"><a class="badge crit" href="<?= url('sign') ?>" title="Les postes refusent un logiciel non signé">🔏 Non signé — à signer</a></div><?php endif; ?>
      <?php if ($p['nko'] || $p['nupd']): ?><div class="pkg-badges">
        <?php if ($p['nupd']): ?><a href="<?= url('package', ['id' => $p['id']]) ?>" class="badge warn" title="Postes ayant une version plus ancienne">⟳ <?= (int)$p['nupd'] ?> à mettre à jour</a><?php endif; ?>
        <?php if ($p['nko']): ?><a href="<?= url('package', ['id' => $p['id']]) ?>#states" class="badge crit"><?= (int)$p['nko'] ?> échec(s)</a><?php endif; ?>
      </div><?php endif; ?>
      <?= $pct === null ? '<div class="small muted pkg-foot">Pas encore déployé</div>' : compliance_bar($pct, $p['nok'] . ' poste(s) conforme(s) sur ' . $p['nstate']) ?>
      <?php if (can('tech')): ?>
      <div class="pkg-actions">
        <button type="button" class="sm primary" data-deploy="<?= $p['id'] ?>" data-name="<?= h($p['name']) ?>">Déployer…</button>
        <a class="btn sm" href="<?= url('package', ['id' => $p['id']]) ?>">Détails</a>
        <?php if ($p['nupd']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="update_now"><input type="hidden" name="package_id" value="<?= $p['id'] ?>">
          <button class="sm" data-confirm="Mettre à jour « <?= h($p['name']) ?> » maintenant sur <?= (int)$p['nupd'] ?> poste(s) ?">⟳ Mettre à jour</button></form><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
<?php else: ?>
  <div class="card">
  <table><thead><tr><th>Logiciel</th><th>Catégorie</th><th>Version</th><th>Plateforme</th><th>Type</th><th class="num">Installé (inventaire)</th><th class="num">Groupes</th><th>Conformité</th><th class="num">Échecs</th><?= can('tech') ? '<th></th>' : '' ?></tr></thead><tbody>
  <?php foreach ($list as $p): ?>
    <tr><td><a href="<?= url('package', ['id' => $p['id']]) ?>"><b><?= h($p['name']) ?></b></a><div class="small muted"><?= h($p['description']) ?></div></td>
      <td class="small"><?= h(PACKAGE_CATEGORIES[$p['category']][0] ?? '') ?></td>
      <td class="mono"><?= h($p['version']) ?></td><td><?= platform_badge($p['platform']) ?></td>
      <td><span class="badge"><?= h(PACKAGE_KINDS[$p['kind'] ?? 'custom'] ?? $p['kind']) ?></span></td>
      <td class="num"><?= $p['ninstalled'] ?></td><td class="num"><?= (int)$p['ngroups'] ?></td>
      <td style="min-width:120px"><?= $p['nstate'] ? compliance_bar($p['nok'] * 100 / $p['nstate']) : '<span class="muted small">—</span>' ?></td>
      <td class="num"><?= $p['nko'] ? '<span class="badge crit">' . (int)$p['nko'] . '</span>' : 0 ?></td>
      <?php if (can('tech')): ?><td><button type="button" class="sm" data-deploy="<?= $p['id'] ?>" data-name="<?= h($p['name']) ?>">Déployer…</button></td><?php endif; ?></tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
<?php endif; ?>

<?php if (can('tech')): ?>
<dialog id="deploy-dlg" class="dlg">
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="assign"><input type="hidden" name="package_id" id="dp-id">
    <h2>Déployer <span id="dp-name"></span></h2>
    <label>Sur le groupe</label>
    <select name="group_id" class="w100"><?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>"><?= h($g['name']) ?></option><?php endforeach; ?></select>
    <label>Action</label>
    <label class="inline"><input type="radio" name="action" value="install" checked> Installer et maintenir installé</label>
    <label class="inline"><input type="radio" name="action" value="uninstall"> Désinstaller et maintenir absent</label>
    <label>Quand</label>
    <label class="inline"><input type="radio" name="timing" value="" checked> Réglage par défaut <span class="muted">(<?= h(mb_strtolower(DEPLOY_TIMINGS[deploy_timing_default()])) ?>)</span></label>
    <label class="inline"><input type="radio" name="timing" value="immediate"> ⚡ Immédiatement, au prochain contact du poste</label>
    <label class="inline"><input type="radio" name="timing" value="shutdown"> ⏻ À l'arrêt ou au redémarrage du poste (sans gêner l'utilisateur)</label>
    <p class="small muted">Les postes du groupe (et de ses sous-groupes) appliquent l'affectation à leur prochain contact, en s'étalant dans le temps sur les grands parcs.</p>
    <p style="display:flex;gap:8px;justify-content:flex-end"><button type="button" onclick="this.closest('dialog').close()">Annuler</button><button class="primary">Déployer</button></p>
  </form>
</dialog>
<script>
document.querySelectorAll('[data-deploy]').forEach(function (b) {
  b.addEventListener('click', function () {
    document.getElementById('dp-id').value = b.dataset.deploy;
    document.getElementById('dp-name').textContent = '« ' + b.dataset.name + ' »';
    document.getElementById('deploy-dlg').showModal();
  });
});
</script>
<?php endif; ?>
<?php layout_footer();
