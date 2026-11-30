<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role('tech');
    $name = (string)($_POST['name'] ?? '');
    $ids = array_map('intval', (array)($_POST['ids'] ?? []));
    $n = 0;
    $warn = [];
    foreach ($ids as $aid) {
        if (!val('SELECT 1 FROM software WHERE agent_id = ? AND name = ?', [$aid, $name])) continue;
        $warn = array_merge($warn, queue_software_uninstall($aid, $name));
        $n++;
    }
    audit('software.uninstall', "$name sur $n poste(s)");
    flash("Désinstallation de « $name » programmée sur $n poste(s). Suivi dans Tâches.");
    foreach (array_unique($warn) as $w) flash($w, 'info');
    redirect(url('software', ['name' => $name]));
}
$q = trim((string)($_GET['q'] ?? ''));
$name = (string)($_GET['name'] ?? '');
$kind = in_array($_GET['kind'] ?? '', ['apps', 'system', 'all'], true) ? $_GET['kind'] : 'apps';
$kindSql = ['apps' => ' AND COALESCE(s.is_system, 0) = 0', 'system' => ' AND s.is_system = 1', 'all' => ''][$kind];

layout_header('Inventaire logiciel', 'software');
page_title('Inventaire logiciel', '<a class="btn" href="' . url('export', ['what' => 'software', 'q' => $q]) . '">Exporter CSV</a>');
?>
<form class="filters" method="get"><input type="hidden" name="p" value="software">
  <input type="hidden" name="kind" value="<?= h($kind) ?>">
  <input name="q" value="<?= h($q) ?>" placeholder="Rechercher un logiciel…" style="min-width:300px"><button>Rechercher</button>
  <span class="seg" style="margin-left:8px">
    <?php foreach (['apps' => 'Applications', 'system' => 'Composants système', 'all' => 'Tout'] as $k => $l): ?>
      <a class="<?= $kind === $k ? 'on' : '' ?>" href="<?= url('software', array_filter(['q' => $q, 'kind' => $k])) ?>"><?= $l ?></a><?php endforeach; ?>
  </span></form>
<?php if ($name !== ''):
    $list = rows('SELECT s.version, a.id, a.hostname, a.platform FROM software s JOIN agents a ON a.id = s.agent_id WHERE s.name = ? ORDER BY s.version, a.hostname', [$name]); ?>
  <div class="card"><h2><?= h($name) ?> — <?= count($list) ?> poste(s)</h2>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="name" value="<?= h($name) ?>">
    <table><thead><tr><?php if (can('tech')): ?><th><input type="checkbox" data-checkall="ids[]" checked></th><?php endif; ?><th>Poste</th><th>OS</th><th>Version</th></tr></thead><tbody>
    <?php foreach ($list as $l): ?><tr><?php if (can('tech')): ?><td><input type="checkbox" name="ids[]" value="<?= $l['id'] ?>" checked></td><?php endif; ?>
      <td><a href="<?= url('agent', ['id' => $l['id']]) ?>#sw"><?= h($l['hostname']) ?></a></td><td><?= platform_badge($l['platform']) ?></td><td class="mono"><?= h($l['version']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php if (can('tech') && $list): ?><p><button class="danger" data-confirm="Désinstaller « <?= h($name) ?> » des postes cochés ?">Désinstaller des postes cochés</button></p><?php endif; ?>
    </form>
    <p><a href="<?= url('software', ['q' => $q]) ?>">← Retour</a></p></div>
<?php else:
    $list = rows('SELECT s.name, COUNT(DISTINCT s.agent_id) n, COUNT(DISTINCT s.version) nv, MAX(s.publisher) publisher
                  FROM software s WHERE lower(s.name) LIKE ?' . $kindSql . ' GROUP BY s.name ORDER BY n DESC, s.name LIMIT 500', ['%' . strtolower($q) . '%']); ?>
  <div class="card"><table><thead><tr><th>Logiciel</th><th>Éditeur</th><th>Postes</th><th>Versions</th></tr></thead><tbody>
    <?php foreach ($list as $l): ?><tr><td><a href="<?= url('software', ['name' => $l['name'], 'q' => $q]) ?>"><?= h($l['name']) ?></a></td>
      <td class="small muted"><?= h($l['publisher']) ?></td><td class="num"><?= (int)$l['n'] ?></td><td class="num"><?= (int)$l['nv'] ?></td></tr><?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="4" class="muted">Aucun résultat.</td></tr><?php endif; ?>
  </tbody></table><p class="small muted">500 résultats maximum affichés.</p></div>
<?php endif; layout_footer();
