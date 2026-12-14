<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Tableau de bord : état du parc, points d'attention, tendances, plus gros consommateurs, activité
$now = time();
$since = $now - online_seconds();

// Données JSON des tendances (chargées après l'affichage de la page)
if (($_GET['format'] ?? '') === 'trend') {
    $from = $now - 7 * 86400;
    $from -= $from % 3600;
    $rollup = max($from, (int)setting('rollup_until', 0));
    $pts = [];
    foreach (rows('SELECT ts, COUNT(*) n, AVG(cpu_avg) cpu, AVG(mem_avg) mem FROM metrics_hourly WHERE ts >= ? AND ts < ? GROUP BY ts ORDER BY ts', [$from, $rollup]) as $r) {
        $pts[(int)$r['ts']] = [(int)$r['n'], (float)$r['cpu'], (float)$r['mem']];
    }
    foreach (rows('SELECT ts - (ts % 3600) h, COUNT(DISTINCT agent_id) n, AVG(cpu) cpu, AVG(mem) mem FROM metrics WHERE ts >= ? GROUP BY ts - (ts % 3600) ORDER BY h', [$rollup]) as $r) {
        $pts[(int)$r['h']] = [(int)$r['n'], (float)$r['cpu'], (float)$r['mem']];
    }
    ksort($pts);
    $out = ['from' => $from, 'to' => $now, 'online' => [], 'cpu' => [], 'mem' => []];
    foreach ($pts as $ts => [$n, $c, $m]) {
        $out['online'][] = [$ts, $n];
        $out['cpu'][] = [$ts, round($c, 1)];
        $out['mem'][] = [$ts, round($m, 1)];
    }
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

$total = (int)val('SELECT COUNT(*) FROM agents');
$online = (int)val('SELECT COUNT(*) FROM agents WHERE last_seen >= ?', [$since]);
$byOs = rows('SELECT platform, COUNT(*) n FROM agents GROUP BY platform ORDER BY n DESC');
$nAlerts = (int)val('SELECT COUNT(*) FROM alerts WHERE resolved_at IS NULL');
$nCrit = (int)val("SELECT COUNT(*) FROM alerts WHERE resolved_at IS NULL AND level = 'critical'");
$ps = row("SELECT SUM(CASE WHEN status IN ('installed','absent') THEN 1 ELSE 0 END) ok,
                  SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) ko, COUNT(*) n FROM package_state");
$compliance = $ps && $ps['n'] ? $ps['ok'] * 100 / $ps['n'] : 100;
$latest = agent_latest_version();
$outdated = $latest !== '' ? (int)val('SELECT COUNT(*) FROM agents WHERE agent_version IS NULL OR agent_version <> ?', [$latest]) : 0;

// Points d'attention : uniquement ce qui demande une action
$attention = [];
$add = function ($n, $level, $label, $href) use (&$attention) { if ($n > 0) $attention[] = compact('n', 'level', 'label', 'href'); };
$add($nCrit, 'crit', 'alerte(s) critique(s) en cours', url('alerts'));
$add((int)($ps['ko'] ?? 0), 'crit', 'déploiement(s) en échec', url('tasks', ['status' => 'failed']));
$add((int)val('SELECT COUNT(*) FROM agents WHERE disk_pct >= 90'), 'crit', 'poste(s) avec un disque plein à plus de 90 %', url('agents', ['sort' => 'disk', 'dir' => 'desc']));
$add((int)val('SELECT COUNT(*) FROM agents WHERE last_seen < ?', [$now - 7 * 86400]), 'warn', 'poste(s) hors ligne depuis plus de 7 jours', url('agents', ['state' => 'offline', 'sort' => 'seen']));
$add((int)val('SELECT COUNT(*) FROM agents WHERE last_seen >= ? AND uptime > ?', [$since, 30 * 86400]), 'warn', 'poste(s) allumé(s) depuis plus de 30 jours sans redémarrage', url('agents', ['state' => 'online']));
$add((int)val('SELECT COUNT(DISTINCT agent_id) FROM package_updates WHERE failures >= 2'), 'crit', 'poste(s) où une mise à jour de logiciel échoue', url('updates'));
$add((int)val('SELECT COUNT(DISTINCT agent_id) FROM package_updates'), 'warn', 'poste(s) avec un logiciel du catalogue à mettre à jour', url('updates'));
$bk = backup_status();
if (can('admin') && (!$bk || empty($bk['ok']) || (int)$bk['at'] < $now - 2 * 86400)) {
    $attention[] = ['n' => '!', 'level' => 'crit', 'label' => !$bk ? 'aucune sauvegarde du serveur n\'a encore été faite' : (empty($bk['ok'])
        ? 'la dernière sauvegarde du serveur a échoué : ' . mb_strimwidth((string)($bk['error'] ?? ''), 0, 80, '…') : 'dernière sauvegarde du serveur il y a plus de 2 jours'),
        'href' => url('database')];
}
$add($outdated, 'info', 'agent(s) pas encore en version ' . $latest, url('agents', ['state' => 'outdated', 'sort' => 'agent']));
$add((int)val('SELECT COUNT(*) FROM agents WHERE inventory_at IS NULL'), 'info', 'poste(s) sans inventaire', url('agents', ['state' => 'noinv']));
$add((int)val("SELECT COUNT(*) FROM agents WHERE rustdesk_id IS NULL OR rustdesk_id = ''"), 'info', 'poste(s) sans prise en main RustDesk', url('agents', ['state' => 'nord']));

$top = [
    'cpu' => rows('SELECT id, hostname, platform, cpu_pct v FROM agents WHERE last_seen >= ? AND cpu_pct IS NOT NULL ORDER BY cpu_pct DESC LIMIT 6', [$since]),
    'mem' => rows('SELECT id, hostname, platform, mem_pct v FROM agents WHERE last_seen >= ? AND mem_pct IS NOT NULL ORDER BY mem_pct DESC LIMIT 6', [$since]),
    'disk' => rows('SELECT id, hostname, platform, disk_pct v FROM agents WHERE disk_pct IS NOT NULL ORDER BY disk_pct DESC LIMIT 6'),
];
$models = rows("SELECT model, COUNT(*) n FROM agents WHERE model IS NOT NULL AND model <> '' GROUP BY model ORDER BY n DESC LIMIT 5");
$chassis = rows("SELECT chassis, COUNT(*) n FROM agents WHERE chassis IS NOT NULL AND chassis <> '' GROUP BY chassis ORDER BY n DESC LIMIT 5");
$openAlerts = rows('SELECT a.*, g.hostname FROM alerts a LEFT JOIN agents g ON g.id = a.agent_id WHERE a.resolved_at IS NULL ORDER BY a.created_at DESC LIMIT 8');
$recent = rows('SELECT t.*, g.hostname, p.name pkg FROM tasks t LEFT JOIN agents g ON g.id = t.agent_id
                LEFT JOIN packages p ON p.id = t.package_id ORDER BY t.id DESC LIMIT 10');
$u = current_user();
$h = (int)date('G');
$hello = ($h < 6 || $h >= 18 ? 'Bonsoir' : 'Bonjour') . ' ' . $u['username'];

layout_header('Tableau de bord', 'dashboard');
?>
<div class="dash-hello">
  <div>
    <h1><?= h($hello) ?></h1>
    <p class="muted"><?= $total ? ($attention ? count($attention) . ' point(s) demandent votre attention.' : 'Tout est en ordre sur le parc. ✨') : 'Bienvenue dans OpenVigie.' ?></p>
  </div>
  <button type="button" class="search-btn" data-search>🔍 Rechercher un poste, un logiciel… <kbd>Ctrl</kbd><kbd>K</kbd></button>
</div>

<div class="kpis">
  <a class="kpi" href="<?= url('agents') ?>"><span>Postes</span><b><?= $total ?></b>
    <small class="muted"><?= implode(' · ', array_map(fn($o) => (int)$o['n'] . ' ' . (PLATFORMS[$o['platform']] ?? $o['platform']), $byOs)) ?: '—' ?></small></a>
  <a class="kpi" href="<?= url('agents', ['state' => 'online']) ?>"><span>En ligne</span><b class="ok"><?= $online ?></b>
    <small class="muted"><?= $total ? round($online * 100 / $total) : 0 ?> % du parc · <?= $total - $online ?> hors ligne</small></a>
  <a class="kpi" href="<?= url('alerts') ?>"><span>Alertes ouvertes</span><b class="<?= $nCrit ? 'crit' : ($nAlerts ? 'warn' : '') ?>"><?= $nAlerts ?></b>
    <small class="muted"><?= $nCrit ?> critique(s)</small></a>
  <a class="kpi" href="<?= url('packages') ?>"><span>Conformité des déploiements</span><b><?= floor($compliance) ?> %</b>
    <?= compliance_bar($compliance) ?></a>
  <a class="kpi" href="<?= url('agents', ['sort' => 'agent']) ?>"><span>Agents à jour</span><b class="<?= $outdated ? '' : 'ok' ?>"><?= $total - $outdated ?></b>
    <small class="muted"><?= $latest !== '' ? 'version ' . h($latest) : '' ?><?= $outdated ? ' · ' . $outdated . ' en attente' : '' ?></small></a>
</div>

<?php if ($total === 0): ?>
<div class="card">
  <h2>Aucun poste enrôlé</h2>
  <p>Installez l'agent sur un premier poste. Les commandes prêtes à copier se trouvent dans
  <a href="<?= url('settings') ?>#enroll">Réglages › Enrôlement</a>.</p>
</div>
<?php else: ?>

<div class="dash-grid">
  <div class="card">
    <h2>Points d'attention</h2>
    <?php if (!$attention): ?>
      <div class="all-good">✓ Rien à signaler</div>
    <?php else: ?>
    <ul class="attn">
      <?php foreach ($attention as $at): ?>
        <li class="<?= $at['level'] ?>"><a href="<?= $at['href'] ?>"><b><?= $at['n'] ?></b><span><?= h($at['label']) ?></span><i>→</i></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Postes en ligne — 7 derniers jours</h2>
    <div id="c-online" class="lc-box"></div>
    <h2 style="margin-top:14px">Charge moyenne du parc</h2>
    <div id="c-load" class="lc-box"></div>
  </div>
</div>

<div class="dash-grid three">
  <div class="card">
    <div class="card-head"><h2>Plus gros consommateurs</h2>
      <div class="seg" id="top-seg"><button type="button" data-top="cpu" class="on">Processeur</button><button type="button" data-top="mem">Mémoire</button><button type="button" data-top="disk">Disque</button></div></div>
    <?php foreach ($top as $k => $list): ?>
      <table class="top" data-top-list="<?= $k ?>" <?= $k !== 'cpu' ? 'hidden' : '' ?>><tbody>
        <?php if (!$list): ?><tr><td class="muted">Aucune mesure.</td></tr><?php endif; ?>
        <?php foreach ($list as $t): ?>
          <tr><td><a href="<?= url('agent', ['id' => $t['id']]) ?>"><?= h($t['hostname']) ?></a></td><td style="width:55%"><?= pct_bar($t['v']) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
    <?php endforeach; ?>
    <p class="small" style="margin-bottom:0"><a href="<?= url('agents', ['sort' => 'cpu', 'dir' => 'desc']) ?>" id="top-more">Voir tous les postes →</a></p>
  </div>

  <div class="card">
    <h2>Composition du parc</h2>
    <?php $bars = function ($items, $label, $link) use ($total) { ?>
      <?php foreach ($items as $it): ?>
        <a class="frow" href="<?= $link($it) ?>"><span class="fl"><?= $label($it) ?></span><span class="fb"><i style="width:<?= $total ? round($it['n'] * 100 / $total, 1) : 0 ?>%"></i></span><span class="fn"><?= (int)$it['n'] ?></span></a>
      <?php endforeach; ?>
    <?php }; ?>
    <h3>Systèmes</h3>
    <?php $bars($byOs, fn($o) => platform_badge($o['platform']), fn($o) => url('agents', ['os' => $o['platform']])); ?>
    <?php if ($chassis): ?><h3>Types</h3><?php $bars($chassis, fn($o) => device_icon($o['chassis']) . ' ' . h($o['chassis']), fn($o) => url('hardware', ['chassis' => $o['chassis']])); ?><?php endif; ?>
    <?php if ($models): ?><h3>Modèles les plus courants</h3><?php $bars($models, fn($o) => h($o['model']), fn($o) => url('hardware', ['model' => $o['model']])); ?><?php endif; ?>
  </div>

  <div class="card">
    <h2>Alertes ouvertes</h2>
    <?php if (!$openAlerts): ?><div class="all-good">✓ Aucune alerte</div><?php else: ?>
    <ul class="feed">
      <?php foreach ($openAlerts as $al): ?>
        <li class="<?= $al['level'] === 'critical' ? 'crit' : '' ?>"><i>⚠</i><div>
          <?php if ($al['agent_id']): ?><a href="<?= url('agent', ['id' => $al['agent_id']]) ?>"><b><?= h($al['hostname']) ?></b></a> — <?php endif; ?><?= h($al['message']) ?>
          <small class="muted"><?= fmt_ago((int)$al['created_at']) ?></small></div></li>
      <?php endforeach; ?>
    </ul>
    <p class="small" style="margin-bottom:0"><a href="<?= url('alerts') ?>">Toutes les alertes (<?= $nAlerts ?>) →</a></p>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <h2>Activité récente</h2>
  <?php $tasks = $recent; include __DIR__ . '/_tasks_table.php'; ?>
  <p class="small" style="margin-bottom:0"><a href="<?= url('tasks') ?>">Toutes les tâches →</a></p>
</div>
<?php endif; ?>

<script src="assets/charts.js?v=<?= APP_VERSION ?>"></script>
<script>
(function () {
  var C = window.ParcCharts;
  document.querySelectorAll('#top-seg button').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('#top-seg button').forEach(function (x) { x.classList.toggle('on', x === b); });
      document.querySelectorAll('[data-top-list]').forEach(function (t) { t.hidden = t.dataset.topList !== b.dataset.top; });
      document.getElementById('top-more').href = 'index.php?p=agents&sort=' + b.dataset.top + '&dir=desc';
    });
  });
  if (!C || !document.getElementById('c-online')) return;
  fetch('index.php?p=dashboard&format=trend', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
    var base = { from: d.from, to: d.to, gap: 3 * 3600, height: 150 };
    C.LineChart(document.getElementById('c-online'), Object.assign({ series: [{ name: 'Postes en ligne', color: '#2a78d6', points: d.online, area: true }], format: function (v) { return Math.round(v); } }, base));
    C.LineChart(document.getElementById('c-load'), Object.assign({ series: [{ name: 'Processeur', color: '#2a78d6', points: d.cpu }, { name: 'Mémoire', color: '#eb6834', points: d.mem }], max: 100, format: C.pct }, base));
  });
})();
</script>
<?php layout_footer();
