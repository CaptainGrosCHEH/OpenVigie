<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Inventaire matériel du parc : répartitions, filtres, tri, colonnes au choix, export
$f = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'manufacturer' => (string)($_GET['manufacturer'] ?? ''),
    'model' => (string)($_GET['model'] ?? ''),
    'chassis' => (string)($_GET['chassis'] ?? ''),
    'os' => (string)($_GET['os'] ?? ''),
    'ram' => (string)($_GET['ram'] ?? ''),
    'cpu' => (string)($_GET['cpu'] ?? ''),
    'group' => (int)($_GET['group'] ?? 0),
];
$where = ['1=1'];
$args = [];
if ($f['q'] !== '') {
    $where[] = '(lower(a.hostname) LIKE ? OR lower(a.serial) LIKE ? OR lower(a.model) LIKE ? OR lower(a.cpu_name) LIKE ? OR lower(a.logged_user) LIKE ?)';
    array_push($args, ...array_fill(0, 5, '%' . strtolower($f['q']) . '%'));
}
foreach (['manufacturer', 'model', 'chassis', 'cpu' => 'cpu_name'] as $k => $col) {
    if (is_int($k)) $k = $col;
    if ($f[$k] !== '') { $where[] = "a.$col = ?"; $args[] = $f[$k]; }
}
if (isset(PLATFORMS[$f['os']])) { $where[] = 'a.platform = ?'; $args[] = $f['os']; }
$ramBands = ['4' => [0, 5], '8' => [5, 9], '16' => [9, 17], '32' => [17, 33], '64' => [33, 100000]];
if (isset($ramBands[$f['ram']])) {
    [$lo, $hi] = $ramBands[$f['ram']];
    $where[] = 'a.ram_total >= ? AND a.ram_total < ?';
    array_push($args, $lo * 1073741824, $hi * 1073741824);
}
if ($f['group']) {
    $g = row('SELECT * FROM pc_groups WHERE id = ?', [$f['group']]);
    if ($g && !$g['is_all']) {
        $gids = array_merge([(int)$g['id']], group_descendants((int)$g['id']));
        $where[] = 'a.id IN (SELECT agent_id FROM group_members WHERE group_id IN (' . in_ph($gids) . '))';
        array_push($args, ...$gids);
    }
}
$W = implode(' AND ', $where);

$sorts = ['hostname' => 'a.hostname', 'manufacturer' => 'a.manufacturer', 'model' => 'a.model', 'serial' => 'a.serial', 'chassis' => 'a.chassis',
    'cpu' => 'a.cpu_name', 'cores' => 'a.cpu_cores', 'ram' => 'a.ram_total', 'disk' => 'a.disk_total', 'os' => 'a.os_name', 'bios' => 'a.bios_version',
    'install' => 'a.os_install', 'user' => 'a.logged_user', 'seen' => 'a.last_seen', 'ip' => 'a.ip'];
$sort = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'hostname';
$dir = ($_GET['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';

// export CSV de la sélection filtrée
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventaire-materiel-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Poste', 'Fabricant', 'Modèle', 'N° série', 'Type', 'Processeur', 'Cœurs', 'RAM (Go)', 'Disques (Go)', 'Système', 'BIOS',
        'Installé le', 'Utilisateur', 'IP', 'Dernier contact'], ';');
    foreach (rows("SELECT a.* FROM agents a WHERE $W ORDER BY {$sorts[$sort]} $dir", $args) as $a) {
        fputcsv($out, csv_safe([$a['hostname'], $a['manufacturer'], $a['model'], $a['serial'], $a['chassis'], $a['cpu_name'], $a['cpu_cores'],
            $a['ram_total'] ? round($a['ram_total'] / 1073741824) : '', $a['disk_total'] ? round($a['disk_total'] / 1e9) : '',
            $a['os_name'], $a['bios_version'], $a['os_install'], $a['logged_user'], $a['ip'], $a['last_seen'] ? date('Y-m-d H:i', (int)$a['last_seen']) : '']), ';');
    }
    audit('export', 'inventaire matériel');
    exit;
}

$per = (int)($_GET['per'] ?? 100);
if (!in_array($per, [50, 100, 250, 500, 1000], true)) $per = 100;
$total = (int)val("SELECT COUNT(*) FROM agents a WHERE $W", $args);
$pages = max(1, (int)ceil($total / $per));
$pageNo = min(max(1, (int)($_GET['n'] ?? 1)), $pages);
$list = rows("SELECT a.id, a.hostname, a.platform, a.manufacturer, a.model, a.serial, a.chassis, a.cpu_name, a.cpu_cores, a.ram_total, a.disk_total,
    a.os_name, a.bios_version, a.os_install, a.logged_user, a.ip, a.last_seen, a.inventory_at
    FROM agents a WHERE $W ORDER BY {$sorts[$sort]} $dir, a.hostname LIMIT $per OFFSET " . (($pageNo - 1) * $per), $args);

// répartitions (sur la sélection filtrée)
$facet = function (string $expr, int $limit = 8) use ($W, $args) {
    return rows("SELECT $expr k, COUNT(*) n FROM agents a WHERE $W GROUP BY $expr ORDER BY n DESC LIMIT $limit", $args);
};
$byMan = $facet('a.manufacturer');
$byModel = $facet('a.model', 10);
$byChassis = $facet('a.chassis');
$byOs = $facet('a.os_name');
$byRam = rows("SELECT CASE WHEN a.ram_total < 5368709120 THEN '4' WHEN a.ram_total < 9663676416 THEN '8' WHEN a.ram_total < 18253611008 THEN '16'
    WHEN a.ram_total < 35433480192 THEN '32' ELSE '64' END k, COUNT(*) n FROM agents a WHERE $W AND a.ram_total IS NOT NULL GROUP BY k ORDER BY MIN(a.ram_total)", $args);
$noInv = (int)val("SELECT COUNT(*) FROM agents a WHERE $W AND a.inventory_at IS NULL", $args);

$qs = fn(array $over) => url('hardware', array_filter(array_merge($f + ['sort' => $sort, 'dir' => strtolower($dir), 'per' => $per], $over),
    fn($v) => $v !== '' && $v !== 0 && $v !== null));
$th = function (string $key, string $label, string $col) use ($sort, $dir, $qs): string {
    $on = $sort === $key;
    return '<th data-col="' . $col . '"><a class="sortlink' . ($on ? ' on' : '') . '" href="' . h($qs(['sort' => $key, 'dir' => $on && $dir === 'ASC' ? 'desc' : 'asc', 'n' => 1])) . '">'
        . h($label) . ($on ? ($dir === 'ASC' ? ' ▲' : ' ▼') : '') . '</a></th>';
};
$facetCard = function (string $title, array $data, string $param, callable $label = null) use ($qs, $f, $total): string {
    if (!$data) return '';
    $max = max(array_column($data, 'n'));
    $h = '<div class="facet"><h3>' . h($title) . '</h3>';
    foreach ($data as $d) {
        $k = (string)$d['k'];
        $on = $f[$param] === $k;
        $text = $label ? $label($k) : ($k === '' ? '(inconnu)' : $k);
        $h .= '<a class="frow' . ($on ? ' on' : '') . '" href="' . h($qs([$param => $on ? '' : $k, 'n' => 1])) . '" title="' . h($text) . '">'
            . '<span class="fl">' . h($text) . '</span><span class="fb"><i style="width:' . round($d['n'] * 100 / $max) . '%"></i></span><span class="fn">' . (int)$d['n'] . '</span></a>';
    }
    return $h . '</div>';
};
$groups = rows('SELECT id, name, is_all FROM pc_groups WHERE is_all = 0 ORDER BY name');
$cols = ['manufacturer' => 'Fabricant', 'model' => 'Modèle', 'serial' => 'N° série', 'chassis' => 'Type', 'cpu' => 'Processeur', 'cores' => 'Cœurs',
    'ram' => 'RAM', 'disk' => 'Disques', 'os' => 'Système', 'bios' => 'BIOS', 'install' => 'Installé le', 'user' => 'Utilisateur', 'ip' => 'IP', 'seen' => 'Vu'];
$defaultCols = ['manufacturer', 'model', 'serial', 'chassis', 'cpu', 'ram', 'disk', 'os', 'seen'];

layout_header('Inventaire matériel', 'hardware');
page_title('Inventaire matériel <span class="badge">' . $total . '</span>',
    '<button type="button" class="btn" id="colbtn">☷ Colonnes</button><a class="btn" href="' . h($qs(['format' => 'csv'])) . '">⬇ Exporter CSV</a>');
?>
<form class="filters" method="get">
  <input type="hidden" name="p" value="hardware">
  <input name="q" value="<?= h($f['q']) ?>" placeholder="Nom, n° de série, modèle, processeur, utilisateur…" style="min-width:320px">
  <select name="os"><option value="">Tous systèmes</option><?php foreach (PLATFORMS as $k => $l): ?><option value="<?= $k ?>" <?= $f['os'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <select name="group"><option value="0">Tous les groupes</option><?php foreach ($groups as $g): ?><option value="<?= $g['id'] ?>" <?= $f['group'] == $g['id'] ? 'selected' : '' ?>><?= h($g['name']) ?></option><?php endforeach; ?></select>
  <?php foreach (['manufacturer', 'model', 'chassis', 'ram', 'cpu'] as $k): if ($f[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= h($f[$k]) ?>"><?php endif; endforeach; ?>
  <button>Filtrer</button>
  <?php foreach (['manufacturer' => 'Fabricant', 'model' => 'Modèle', 'chassis' => 'Type', 'ram' => 'RAM', 'cpu' => 'Processeur'] as $k => $l): if ($f[$k] !== ''): ?>
    <a class="chip" href="<?= h($qs([$k => '', 'n' => 1])) ?>" title="Retirer ce filtre"><?= h($l) ?> : <?= h($k === 'ram' ? $f[$k] . ' Go' : $f[$k]) ?> ✕</a>
  <?php endif; endforeach; ?>
  <?php if (array_filter($f)): ?><a href="<?= url('hardware') ?>">Tout effacer</a><?php endif; ?>
</form>

<div class="facets">
  <?= $facetCard('Fabricant', $byMan, 'manufacturer') ?>
  <?= $facetCard('Modèle', $byModel, 'model') ?>
  <?= $facetCard('Type de machine', $byChassis, 'chassis') ?>
  <?= $facetCard('Mémoire vive', $byRam, 'ram', fn($k) => ($k === '64' ? '≥ 64' : ($k === '4' ? '≤ 4' : '≈ ' . $k)) . ' Go') ?>
  <?= $facetCard('Système', $byOs, 'q') ?>
</div>
<?php if ($noInv): ?><p class="small muted"><?= $noInv ?> poste(s) de la sélection n'ont pas encore envoyé d'inventaire.</p><?php endif; ?>

<div class="card tbl-wrap" style="padding:6px 8px">
<table id="hwtable" class="hwtable">
  <thead><tr><?= $th('hostname', 'Poste', 'host') ?>
    <?= $th('manufacturer', 'Fabricant', 'manufacturer') . $th('model', 'Modèle', 'model') . $th('serial', 'N° série', 'serial') . $th('chassis', 'Type', 'chassis')
      . $th('cpu', 'Processeur', 'cpu') . $th('cores', 'Cœurs', 'cores') . $th('ram', 'RAM', 'ram') . $th('disk', 'Disques', 'disk') . $th('os', 'Système', 'os')
      . $th('bios', 'BIOS', 'bios') . $th('install', 'Installé le', 'install') . $th('user', 'Utilisateur', 'user') . $th('ip', 'IP', 'ip') . $th('seen', 'Vu', 'seen') ?></tr></thead>
  <tbody>
  <?php foreach ($list as $a): ?>
    <tr>
      <td data-col="host" class="nowrap"><span class="dot <?= is_online($a) ? 'on' : '' ?>"></span><a href="<?= url('agent', ['id' => $a['id']]) ?>#hw"><b><?= h($a['hostname']) ?></b></a></td>
      <td data-col="manufacturer"><?= h($a['manufacturer']) ?></td>
      <td data-col="model" class="ellip" title="<?= h($a['model']) ?>"><?= h($a['model']) ?></td>
      <td data-col="serial" class="mono small"><?= h($a['serial']) ?></td>
      <td data-col="chassis" class="small"><?= h($a['chassis']) ?></td>
      <td data-col="cpu" class="small ellip" title="<?= h($a['cpu_name']) ?>"><?= h($a['cpu_name']) ?></td>
      <td data-col="cores" class="num"><?= $a['cpu_cores'] ? (int)$a['cpu_cores'] : '' ?></td>
      <td data-col="ram" class="num nowrap"><?= $a['ram_total'] ? round($a['ram_total'] / 1073741824) . ' Go' : '' ?></td>
      <td data-col="disk" class="num nowrap"><?= $a['disk_total'] ? fmt_bytes($a['disk_total']) : '' ?></td>
      <td data-col="os" class="small"><?= platform_badge($a['platform']) ?> <?= h($a['os_name']) ?></td>
      <td data-col="bios" class="small mono"><?= h($a['bios_version']) ?></td>
      <td data-col="install" class="small"><?= h($a['os_install']) ?></td>
      <td data-col="user" class="small"><?= h($a['logged_user']) ?></td>
      <td data-col="ip" class="mono small"><?= h($a['ip']) ?></td>
      <td data-col="seen" class="small muted nowrap"><?= fmt_ago($a['last_seen'] ? (int)$a['last_seen'] : null) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$list): ?><tr><td colspan="15" class="muted" style="padding:20px;text-align:center">Aucun poste ne correspond.</td></tr><?php endif; ?>
  </tbody>
</table>
<div class="pager">
  <span class="muted small"><?= $total ? (($pageNo - 1) * $per + 1) . '–' . min($total, $pageNo * $per) . ' sur ' . $total : '0' ?></span>
  <?php if ($pageNo > 1): ?><a class="btn sm" href="<?= h($qs(['n' => $pageNo - 1])) ?>">‹ Précédent</a><?php endif; ?>
  <span class="small">Page <?= $pageNo ?> / <?= $pages ?></span>
  <?php if ($pageNo < $pages): ?><a class="btn sm" href="<?= h($qs(['n' => $pageNo + 1])) ?>">Suivant ›</a><?php endif; ?>
  <span class="small muted" style="margin-left:auto">Par page :</span>
  <?php foreach ([50, 100, 250, 500, 1000] as $pp): ?><a class="btn sm <?= $pp === $per ? 'primary' : '' ?>" href="<?= h($qs(['per' => $pp, 'n' => 1])) ?>"><?= $pp ?></a><?php endforeach; ?>
</div>
</div>

<div id="colmenu" class="colmenu" style="display:none">
  <b class="small">Colonnes affichées</b>
  <?php foreach ($cols as $k => $l): ?><label class="inline"><input type="checkbox" value="<?= $k ?>"> <?= h($l) ?></label><?php endforeach; ?>
</div>
<script>
(function () {
  var DEF = <?= json_encode($defaultCols) ?>, KEY = 'parc.hw.cols', cols;
  try { cols = JSON.parse(localStorage.getItem(KEY)) || DEF; } catch (e) { cols = DEF; }
  function apply() {
    document.querySelectorAll('#hwtable [data-col]').forEach(function (c) {
      c.style.display = c.dataset.col === 'host' || cols.indexOf(c.dataset.col) >= 0 ? '' : 'none';
    });
    document.querySelectorAll('#colmenu input').forEach(function (i) { i.checked = cols.indexOf(i.value) >= 0; });
  }
  document.querySelectorAll('#colmenu input').forEach(function (i) {
    i.addEventListener('change', function () {
      cols = Array.from(document.querySelectorAll('#colmenu input:checked')).map(function (x) { return x.value; });
      try { localStorage.setItem(KEY, JSON.stringify(cols)); } catch (e) {}
      apply();
    });
  });
  var menu = document.getElementById('colmenu'), btn = document.getElementById('colbtn');
  btn.addEventListener('click', function (e) {
    e.stopPropagation();
    var r = btn.getBoundingClientRect();
    menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
    menu.style.top = (r.bottom + window.scrollY + 4) + 'px'; menu.style.left = (r.right - 220) + 'px';
  });
  menu.addEventListener('click', function (e) { e.stopPropagation(); });
  document.addEventListener('click', function () { menu.style.display = 'none'; });
  apply();
})();
</script>
<?php layout_footer();
