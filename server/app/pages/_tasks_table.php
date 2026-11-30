<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
/** @var array $tasks  (+ hostname, pkg) */
$showHost = $showHost ?? true;
if (!$tasks): ?>
  <p class="muted">Aucune tâche.</p>
<?php else: ?>
<div class="tbl-wrap"><table>
  <thead><tr><th>#</th><?php if ($showHost): ?><th>Poste</th><?php endif; ?><th>Type</th><th>Détail</th><th>Statut</th>
    <th>Créée</th><th>Par</th><th>Terminée</th><th>Code</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($tasks as $t):
      $pl = json_decode((string)$t['payload'], true) ?: [];
      $detail = '';
      if ($t['type'] === 'update') {
          [$uf, $ut] = parse_update_detail(['kind' => '', 'ref' => ''], (string)($pl['detail'] ?? ''));
          $detail = 'Mettre à jour ' . ($t['pkg'] ?: ($pl['name'] ?? '')) . ($ut !== '' ? ' → ' . $ut : '');
      } elseif ($t['pkg']) $detail = (($pl['action'] ?? 'install') === 'uninstall' ? 'Désinstaller ' : 'Installer ') . $t['pkg'];
      elseif ($t['type'] === 'uninstall_software') $detail = 'Désinstaller ' . ($pl['name'] ?? '');
      elseif ($t['type'] === 'script') $detail = !empty($pl['name']) ? '📚 ' . $pl['name'] : ($pl['shell'] ?? '') . ' : ' . mb_strimwidth(str_replace("\n", ' ⏎ ', (string)($pl['script'] ?? '')), 0, 60, '…');
  ?>
    <tr>
      <td class="muted"><?= (int)$t['id'] ?></td>
      <?php if ($showHost): ?><td><a href="<?= url('agent', ['id' => $t['agent_id']]) ?>#tasks"><?= h($t['hostname'] ?? '?') ?></a></td><?php endif; ?>
      <td><?= h(TASK_TYPES[$t['type']] ?? $t['type']) ?></td>
      <td class="small"><?= h($detail) ?></td>
      <td><?= status_badge($t['status']) ?></td>
      <td class="small muted"><?= fmt_time((int)$t['created_at']) ?></td>
      <td class="small"><?= h($t['created_by']) ?></td>
      <td class="small muted"><?= $t['done_at'] ? fmt_time((int)$t['done_at']) : (in_array($t['status'], ['sent', 'running', 'cancelling'], true) && $t['sent_at'] ? 'depuis ' . fmt_duration(time() - (int)$t['sent_at']) : '—') ?></td>
      <td class="small"><?= $t['exit_code'] !== null ? exit_code_label((int)$t['exit_code']) : '' ?></td>
      <td>
        <?php if ($t['output'] !== null && $t['output'] !== ''): ?>
          <details><summary>Sortie</summary><pre><?= h($t['output']) ?></pre></details>
        <?php endif; ?>
        <?php if (in_array($t['status'], ['pending', 'unsigned', 'sent', 'running'], true) && can('tech')): ?>
          <form method="post" action="<?= url('tasks') ?>" style="display:inline"><?= csrf_field() ?>
            <input type="hidden" name="cancel" value="<?= (int)$t['id'] ?>"><button class="sm danger"><?= in_array($t['status'], ['pending', 'unsigned'], true) ? 'Annuler' : 'Arrêter' ?></button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif;
