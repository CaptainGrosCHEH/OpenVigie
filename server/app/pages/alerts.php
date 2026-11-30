<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    if ($id = (int)post('resolve')) {
        db_update('alerts', ['resolved_at' => time()], 'id = ? AND resolved_at IS NULL', [$id]);
        audit('alert.resolve', "#$id");
    }
    if (post('resolve_all') === '1') {
        q('UPDATE alerts SET resolved_at = ? WHERE resolved_at IS NULL', [time()]);
        audit('alert.resolve_all');
    }
    back(url('alerts'));
}
$show = ($_GET['show'] ?? 'open') === 'all' ? 'all' : 'open';
$alerts = rows('SELECT a.*, g.hostname FROM alerts a LEFT JOIN agents g ON g.id = a.agent_id ' .
    ($show === 'open' ? 'WHERE a.resolved_at IS NULL ' : '') . 'ORDER BY a.created_at DESC LIMIT 500');

layout_header('Alertes', 'alerts');
page_title('Alertes', can('tech') && $show === 'open' && $alerts ? '<form method="post">' . csrf_field() .
    '<input type="hidden" name="resolve_all" value="1"><button data-confirm="Clore toutes les alertes ?">Tout clore</button></form>' : '');
?>
<div class="filters">
  <a class="btn sm <?= $show === 'open' ? 'primary' : '' ?>" href="<?= url('alerts') ?>">Ouvertes</a>
  <a class="btn sm <?= $show === 'all' ? 'primary' : '' ?>" href="<?= url('alerts', ['show' => 'all']) ?>">Historique</a>
</div>
<div class="card"><table><thead><tr><th>Niveau</th><th>Poste</th><th>Message</th><th>Depuis</th><th>Résolue</th><th></th></tr></thead><tbody>
<?php foreach ($alerts as $a): ?>
  <tr><td><span class="badge <?= $a['level'] === 'critical' ? 'crit' : 'warn' ?>"><?= $a['level'] === 'critical' ? 'Critique' : 'Alerte' ?></span></td>
    <td><?php if ($a['agent_id']): ?><a href="<?= url('agent', ['id' => $a['agent_id']]) ?>"><?= h($a['hostname'] ?? '#' . $a['agent_id']) ?></a><?php endif; ?></td>
    <td><?= h($a['message']) ?></td><td class="small muted"><?= fmt_time((int)$a['created_at']) ?></td>
    <td class="small muted"><?= fmt_time($a['resolved_at'] ? (int)$a['resolved_at'] : null) ?></td>
    <td><?php if (!$a['resolved_at'] && can('tech')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="resolve" value="<?= $a['id'] ?>"><button class="sm">Clore</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if (!$alerts): ?><tr><td colspan="6" class="muted">Aucune alerte.</td></tr><?php endif; ?>
</tbody></table></div>
<?php layout_footer();
