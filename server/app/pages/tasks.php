<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    if ($tid = (int)post('cancel')) {
        if (db_update('tasks', ['status' => 'cancelled', 'done_at' => time()], "id = ? AND status IN ('pending','unsigned')", [$tid])) {
            flash('Tâche annulée.');
        } elseif (db_update('tasks', ['status' => 'cancelling'], "id = ? AND status IN ('sent','running')", [$tid])) {
            flash('Arrêt demandé : l\'agent interrompra la tâche à son prochain contact.');
        }
        audit('task.cancel', "#$tid");
    }
    back(url('tasks'));
}

$status = (string)($_GET['status'] ?? '');
$type = (string)($_GET['type'] ?? '');
$page = max(1, (int)($_GET['n'] ?? 1));
$where = ['1=1'];
$args = [];
if ($status !== '') { $where[] = 't.status = ?'; $args[] = $status; }
if (isset(TASK_TYPES[$type])) { $where[] = 't.type = ?'; $args[] = $type; }
$per = 100;
$tasks = rows('SELECT t.*, g.hostname, p.name pkg FROM tasks t LEFT JOIN agents g ON g.id = t.agent_id
               LEFT JOIN packages p ON p.id = t.package_id WHERE ' . implode(' AND ', $where) .
               ' ORDER BY t.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $args);

layout_header('Tâches', 'tasks');
page_title('Tâches');
?>
<form class="filters" method="get"><input type="hidden" name="p" value="tasks">
  <select name="status"><option value="">Tous statuts</option>
    <?php foreach (['pending' => 'En attente', 'sent' => 'Envoyée', 'running' => 'En cours', 'success' => 'Succès', 'failed' => 'Échec', 'timeout' => 'Expirée', 'cancelled' => 'Annulée'] as $k => $l): ?>
      <option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <select name="type"><option value="">Tous types</option>
    <?php foreach (TASK_TYPES as $k => $l): ?><option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <button>Filtrer</button>
</form>
<div class="card"><?php include __DIR__ . '/_tasks_table.php'; ?>
  <p><?php if ($page > 1): ?><a href="<?= url('tasks', ['status' => $status, 'type' => $type, 'n' => $page - 1]) ?>">← Précédent</a> <?php endif; ?>
  <?php if (count($tasks) === $per): ?><a href="<?= url('tasks', ['status' => $status, 'type' => $type, 'n' => $page + 1]) ?>">Suivant →</a><?php endif; ?></p>
</div>
<?php layout_footer();
