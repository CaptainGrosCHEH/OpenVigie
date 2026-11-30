<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require_role('admin');
$q = trim((string)($_GET['q'] ?? ''));
$logs = rows('SELECT * FROM audit_log WHERE lower(action) LIKE ? OR lower(details) LIKE ? OR lower(username) LIKE ? ORDER BY id DESC LIMIT 500',
    array_fill(0, 3, '%' . strtolower($q) . '%'));
layout_header('Journal d\'audit', 'audit');
page_title('Journal d\'audit');
?>
<form class="filters" method="get"><input type="hidden" name="p" value="audit"><input name="q" value="<?= h($q) ?>" placeholder="Rechercher…"><button>Filtrer</button></form>
<div class="card"><table><thead><tr><th>Date</th><th>Utilisateur</th><th>IP</th><th>Action</th><th>Détails</th></tr></thead><tbody>
<?php foreach ($logs as $l): ?><tr><td class="small" style="white-space:nowrap"><?= fmt_time((int)$l['ts']) ?></td><td><?= h($l['username']) ?></td>
  <td class="mono small"><?= h($l['ip']) ?></td><td class="mono small"><?= h($l['action']) ?></td><td class="small"><?= h($l['details']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php layout_footer();
