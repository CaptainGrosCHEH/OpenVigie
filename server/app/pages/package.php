<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_once __DIR__ . '/_package_save.php';

$id = (int)($_GET['id'] ?? 0);
$pkg = row('SELECT * FROM packages WHERE id = ?', [$id]);
if (!$pkg) { flash('Logiciel introuvable.', 'err'); redirect(url('packages')); }
$self = url('package', ['id' => $id]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    switch (post('act')) {
        case 'save':
            package_save($pkg);
            break;
        case 'assign':
            $gid = (int)post('group_id');
            $action = post('action') === 'uninstall' ? 'uninstall' : 'install';
            if (val('SELECT 1 FROM pc_groups WHERE id = ?', [$gid])) {
                assign_package($gid, $id, $action, post('timing'));
                audit('package.assign', $pkg['name'] . " → groupe #$gid ($action)");
                flash('Affectation enregistrée : les postes du groupe l\'appliqueront à leur prochain contact.');
            }
            break;
        case 'unassign':
            q('DELETE FROM group_packages WHERE group_id = ? AND package_id = ?', [(int)post('group_id'), $id]);
            flash('Affectation retirée.');
            break;
        case 'auto_update':
            db_update('packages', ['auto_update' => post('on') === '1' ? 1 : 0], 'id = ?', [$id]);
            audit('package.auto_update', $pkg['name'] . ' → ' . post('on'));
            flash(post('on') === '1' ? '« ' . $pkg['name'] . ' » sera maintenu à jour ' . update_mode_label() . '.' : 'Mises à jour automatiques désactivées.');
            break;
        case 'update_now':
            $n = queue_package_update($pkg, null, current_user()['username']);
            audit('package.update_now', $pkg['name'] . " → $n poste(s)");
            flash($n ? "Mise à jour lancée sur $n poste(s)." : 'Aucun poste à mettre à jour.', $n ? 'ok' : 'info');
            break;
        case 'reset_failed':
            q("DELETE FROM package_state WHERE package_id = ? AND status = 'failed'", [$id]);
            q("UPDATE alerts SET resolved_at = ? WHERE type = ? AND resolved_at IS NULL", [time(), 'deploy_' . $id]);
            flash('Les postes en échec retenteront le déploiement.');
            break;
        case 'delete':
            db_tx(function () use ($id) {
                q('DELETE FROM group_packages WHERE package_id = ?', [$id]);
                q('DELETE FROM package_state WHERE package_id = ?', [$id]);
                q('DELETE FROM package_updates WHERE package_id = ?', [$id]);
                q('DELETE FROM package_exclusions WHERE package_id = ?', [$id]);
                q("UPDATE tasks SET status = 'cancelled' WHERE package_id = ? AND status = 'pending'", [$id]);
                q('DELETE FROM packages WHERE id = ?', [$id]);
            });
            foreach (glob(cfg('packages_dir') . '/' . $id . '/*') ?: [] as $f) @unlink($f);
            @rmdir(cfg('packages_dir') . '/' . $id);
            audit('package.delete', $pkg['name']);
            flash('Logiciel supprimé.');
            redirect(url('packages'));
    }
    redirect($self);
}

$groups = rows('SELECT g.id, g.name, g.source, gp.action, gp.timing FROM group_packages gp JOIN pc_groups g ON g.id = gp.group_id WHERE gp.package_id = ? ORDER BY g.name', [$id]);
$states = rows('SELECT s.*, a.hostname FROM package_state s JOIN agents a ON a.id = s.agent_id WHERE s.package_id = ? ORDER BY s.status, a.hostname', [$id]);
$nFailed = count(array_filter($states, fn($s) => $s['status'] === 'failed'));
$pending = rows('SELECT u.*, a.hostname FROM package_updates u JOIN agents a ON a.id = u.agent_id WHERE u.package_id = ? ORDER BY a.hostname', [$id]);
$whyNot = package_updatable($pkg);

layout_header($pkg['name'], 'packages');
page_title(h($pkg['name']) . ' <span class="muted">' . h($pkg['version']) . '</span> ' . platform_badge($pkg['platform']));
?>
<?php if (signing_enabled()): ?>
  <?php if (package_signed($pkg)): ?><div class="flash ok">🔒 Signé par <?= h((string)$pkg['signed_by']) ?> le <?= fmt_time((int)$pkg['signed_at']) ?>.</div>
  <?php else: ?><div class="flash err">🔏 Ce logiciel n'est pas signé<?= $pkg['manifest_sig'] ? ' (modifié depuis la signature)' : '' ?> : les postes le refusent. <a href="<?= url('sign', ['next' => url('package', ['id' => $id])]) ?>">Le signer</a></div><?php endif; ?>
<?php endif; ?>
<div class="grid g2">
  <div class="card">
    <h2>Déploiement</h2>
    <?php if (!$groups): ?><p class="muted">Ce logiciel n'est encore déployé sur aucun groupe.</p><?php else: ?>
    <table><tbody><?php foreach ($groups as $g): ?><tr><td><a href="<?= url('group', ['id' => $g['id']]) ?>"><?= h($g['name']) ?></a></td>
      <td><?= $g['action'] === 'install' ? '<span class="badge ok">Installer</span>' : '<span class="badge warn">Désinstaller</span>' ?> <?= timing_badge($g['timing']) ?></td>
      <td><?php if (can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="unassign"><input type="hidden" name="group_id" value="<?= $g['id'] ?>"><button class="sm danger">Retirer</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
    <?php if (can('tech')): ?>
    <form method="post" class="form-row" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="act" value="assign">
      <div><select name="group_id" class="w100"><?php foreach (rows('SELECT id, name FROM pc_groups ORDER BY is_all DESC, name') as $g): ?><option value="<?= $g['id'] ?>"><?= h($g['name']) ?></option><?php endforeach; ?></select></div>
      <div style="flex:0 0 140px"><select name="action" class="w100"><option value="install">Installer</option><option value="uninstall">Désinstaller</option></select></div>
      <div style="flex:0 0 200px"><?= timing_select() ?></div>
      <div style="flex:0 0 auto"><button class="primary">Affecter</button></div>
    </form>
    <?php endif; ?>
    <?php if ($pkg['file_name']): ?><p class="small">Fichier : <span class="mono"><?= h($pkg['file_name']) ?></span> · <?= fmt_bytes($pkg['file_size']) ?><br>
      SHA-256 : <span class="mono small"><?= h($pkg['file_sha256']) ?></span></p><?php endif; ?>
  </div>
  <div class="card">
    <h2>État sur les postes</h2>
    <?php if ($nFailed && can('tech')): ?><form method="post" style="margin-bottom:8px"><?= csrf_field() ?><input type="hidden" name="act" value="reset_failed">
      <button class="sm">Retenter sur les <?= $nFailed ?> poste(s) en échec</button></form><?php endif; ?>
    <div class="tbl-wrap" style="max-height:340px"><table><thead><tr><th>Poste</th><th>Action</th><th>État</th><th>Essais</th><th>Mis à jour</th><th>Détail</th></tr></thead><tbody>
    <?php foreach ($states as $s): ?><tr><td><a href="<?= url('agent', ['id' => $s['agent_id']]) ?>#deploy"><?= h($s['hostname']) ?></a></td>
      <td class="small"><?= h($s['action']) ?></td><td><?= status_badge($s['status']) ?></td><td class="num"><?= (int)$s['attempts'] ?></td>
      <td class="small muted"><?= fmt_ago((int)$s['updated_at']) ?></td><td class="small muted"><?= h(mb_strimwidth((string)$s['message'], 0, 90, '…')) ?></td></tr><?php endforeach; ?>
    <?php if (!$states): ?><tr><td colspan="6" class="muted">Aucun résultat pour l'instant.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
</div>
<div class="card">
  <div class="card-head"><h2>Mises à jour</h2>
    <?php if (can('tech') && $whyNot === null): ?>
      <form method="post" class="switch-form"><?= csrf_field() ?><input type="hidden" name="act" value="auto_update"><input type="hidden" name="on" value="<?= $pkg['auto_update'] ? '0' : '1' ?>">
        <button class="<?= $pkg['auto_update'] ? 'on' : '' ?> switch" title="Cliquer pour <?= $pkg['auto_update'] ? 'désactiver' : 'activer' ?>"><i></i> Maintenir à jour</button></form>
    <?php endif; ?></div>
  <?php if ($whyNot !== null): ?><p class="muted"><?= h($whyNot) ?></p>
  <?php else: ?>
    <p class="small muted" style="margin-top:0"><?= $pkg['auto_update'] ? 'Les postes installent automatiquement les nouvelles versions <b>' . h(update_mode_label()) . '</b>.'
      : 'Mises à jour automatiques désactivées : les nouvelles versions sont seulement signalées ci-dessous.' ?>
      <a href="<?= url('settings') ?>#updates">Changer le mode</a></p>
    <?php if (!$pending): ?><p>✓ Aucun poste n'a de mise à jour en attente pour ce logiciel.</p>
    <?php else: ?>
      <?php if (can('tech')): ?><form method="post" style="margin-bottom:8px"><?= csrf_field() ?><input type="hidden" name="act" value="update_now">
        <button class="primary sm" data-confirm="Mettre à jour maintenant sur <?= count($pending) ?> poste(s) ? Le logiciel peut être fermé s'il est ouvert.">⟳ Mettre à jour maintenant (<?= count($pending) ?> poste<?= count($pending) > 1 ? 's' : '' ?>)</button></form><?php endif; ?>
      <div class="tbl-wrap" style="max-height:300px"><table><thead><tr><th>Poste</th><th>Installée</th><th>Disponible</th><th>Détectée</th><th>Échecs</th></tr></thead><tbody>
      <?php foreach ($pending as $u): ?><tr><td><a href="<?= url('agent', ['id' => $u['agent_id']]) ?>#sw"><?= h($u['hostname']) ?></a></td>
        <td class="mono small"><?= h($u['installed'] ?: '—') ?></td><td class="mono small"><b><?= h($u['available'] ?: '?') ?></b></td>
        <td class="small muted"><?= fmt_ago((int)$u['detected_at']) ?></td>
        <td><?= $u['failures'] ? '<span class="badge crit" title="' . h(mb_substr((string)$u['last_error'], -300)) . '">' . (int)$u['failures'] . '</span>' : '' ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  <?php endif; ?>
</div>
<div class="card">
  <h2>Définition</h2>
  <?php if (can('tech')): include __DIR__ . '/_package_form.php'; ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="delete">
      <button class="danger sm" data-confirm="Supprimer ce logiciel du catalogue ? (il ne sera pas désinstallé des postes)">Supprimer du catalogue</button></form>
  <?php else: ?>
    <pre><?= h($pkg['install_cmd']) ?></pre>
  <?php endif; ?>
</div>
<?php layout_footer();
