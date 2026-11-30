<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
function layout_header(string $title, string $active = ''): void
{
    $u = current_user();
    $openAlerts = $u ? (int)val('SELECT COUNT(*) FROM alerts WHERE resolved_at IS NULL') : 0;
    $nav = [
        'dashboard' => ['Tableau de bord', '◧'],
        'agents'    => ['Postes', '▣'],
        'groups'    => ['Groupes', '◫'],
        'packages'  => ['Logiciels', '⬢'],
        'updates'   => ['Mises à jour', '⟳'],
        'hardware'  => ['Inventaire matériel', '▤'],
        'software'  => ['Inventaire logiciel', '☰'],
        'scripts'   => ['Scripts', '›_'],
        'tasks'     => ['Tâches', '↻'],
        'sign'      => ['Signature', '🔏'],
        'alerts'    => ['Alertes', '⚠'],
    ];
    $adminNav = [
        'settings' => ['Réglages', '⚙'],
        'ad'       => ['Active Directory', '⌂'],
        'users'    => ['Utilisateurs', '☺'],
        'database' => ['Base de données', '⛁'],
        'audit'    => ['Journal d\'audit', '✎'],
    ];
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · <?= h(cfg('app_name')) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body>
<?php if ($u): ?>
<aside class="side">
  <div class="brand"><span>◆</span> <?= h(cfg('app_name')) ?></div>
  <button type="button" class="search-mini" data-search>🔍 Rechercher <kbd>Ctrl K</kbd></button>
  <nav>
  <?php $signTodo = $u && signing_enabled() ? signing_todo()['total'] : 0; if (!signing_enabled()) unset($nav['sign']); ?>
  <?php foreach ($nav as $k => [$label, $ico]): ?>
    <a href="<?= url($k) ?>" class="<?= $active === $k ? 'on' : '' ?>"><i><?= $ico ?></i><?= h($label) ?>
      <?php if ($k === 'alerts' && $openAlerts): ?><b class="pill"><?= $openAlerts ?></b><?php endif; ?>
      <?php if ($k === 'sign' && $signTodo): ?><b class="pill warn"><?= $signTodo ?></b><?php endif; ?></a>
  <?php endforeach; ?>
  <?php if (can('admin')): ?>
    <div class="sep">Administration</div>
    <?php foreach ($adminNav as $k => [$label, $ico]): ?>
      <a href="<?= url($k) ?>" class="<?= $active === $k ? 'on' : '' ?>"><i><?= $ico ?></i><?= h($label) ?></a>
    <?php endforeach; ?>
  <?php endif; ?>
  </nav>
  <div class="me">
    <a href="<?= url('account') ?>"><?= h($u['username']) ?></a>
    <small><?= h(ROLE_LABELS[$u['role']] ?? $u['role']) ?></small>
    <form method="post" action="<?= url('logout') ?>"><?= csrf_field() ?><button class="link">Déconnexion</button></form>
    <div class="small" style="opacity:.55;margin-top:6px">OpenVigie <?= h(APP_VERSION) ?> · <a href="<?= h(source_url()) ?>" target="_blank" rel="noopener" style="color:inherit">code source (AGPL)</a></div>
  </div>
</aside>
<?php endif; ?>
<main class="<?= $u ? '' : 'center' ?>">
<?php if ($u && maintenance_on()): ?><div class="flash err">🛠 Maintenance en cours (migration de la base de données) : les agents patientent et les modifications sont suspendues. <a href="<?= url('database') ?>">Voir l'assistant</a></div><?php endif; ?>
<?php foreach (flashes() as [$type, $msg]): ?>
  <div class="flash <?= h($type) ?>"><?= h($msg) ?></div>
<?php endforeach;
}

function layout_footer(): void
{
    ?>
</main>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
<?php
}

function page_title(string $title, string $actions = ''): void
{
    echo '<div class="ptitle"><h1>' . $title . '</h1><div class="actions">' . $actions . '</div></div>';
}

/** Petit graphique SVG (courbes cpu/mem) */
function sparkline(array $series, int $w = 600, int $h = 120): string
{
    $colors = ['cpu' => '#4f8cff', 'mem' => '#2bb673', 'disk' => '#f0a020'];
    $n = 0;
    foreach ($series as $pts) $n = max($n, count($pts));
    if ($n < 2) return '<p class="muted">Pas encore assez de mesures.</p>';
    $svg = '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none">';
    foreach ([25, 50, 75] as $g) {
        $y = $h - $h * $g / 100;
        $svg .= '<line x1="0" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" class="gl"/>';
    }
    foreach ($series as $name => $pts) {
        $c = count($pts);
        if ($c < 2) continue;
        $d = '';
        foreach (array_values($pts) as $i => $v) {
            $x = round($i * $w / ($c - 1), 1);
            $y = round($h - $h * min(100, max(0, (float)$v)) / 100, 1);
            $d .= ($i ? 'L' : 'M') . $x . ' ' . $y;
        }
        $svg .= '<path d="' . $d . '" fill="none" stroke="' . ($colors[$name] ?? '#888') . '" stroke-width="1.6" vector-effect="non-scaling-stroke"/>';
    }
    $svg .= '</svg><div class="legend">';
    foreach (array_keys($series) as $name) {
        $svg .= '<span><i style="background:' . ($colors[$name] ?? '#888') . '"></i>' . strtoupper($name) . '</span>';
    }
    return $svg . '</div>';
}
