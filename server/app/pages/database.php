<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Assistant de migration vers MariaDB / MySQL
require_role('admin');

$driver = db_driver();
$override = is_file(db_override_file()) ? (require db_override_file()) : null;

// ---- actions AJAX ----------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('ajax') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(120);
    $out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };
    $target = $_SESSION['dbm_target'] ?? null;
    try {
        switch (post('act')) {
            case 'test':
                if (!extension_loaded('pdo_mysql')) throw new RuntimeException('L\'extension PHP pdo_mysql n\'est pas installée (voir l\'étape 1).');
                $t = ['host' => trim(post('host')) ?: '127.0.0.1', 'port' => (int)post('port', '3306') ?: 3306, 'name' => trim(post('name')),
                    'user' => trim(post('user')), 'pass' => (string)($_POST['pass'] ?? '')];
                if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $t['name'])) throw new RuntimeException('Nom de base invalide.');
                $info = dbm_probe(dbm_connect($t));
                $_SESSION['dbm_target'] = $t;
                $out(['ok' => true] + $info);
            case 'prepare':
                if (!$target) throw new RuntimeException('Testez d\'abord la connexion.');
                if ($driver !== 'sqlite') throw new RuntimeException('La base actuelle n\'est pas SQLite.');
                maintenance_set(true, 'Migration vers ' . $target['host']);
                sleep(2); // laisse se terminer les requêtes des agents en cours
                $tables = dbm_prepare(db(), dbm_connect($target), post('wipe') === '1');
                $_SESSION['dbm_tables'] = array_column($tables, 'table');
                audit('database.migrate_start', $target['host'] . '/' . $target['name']);
                $out(['ok' => true, 'tables' => $tables]);
            case 'copy':
                if (!$target || !maintenance_on()) throw new RuntimeException('Migration non démarrée.');
                $table = post('table');
                if (!in_array($table, $_SESSION['dbm_tables'] ?? [], true)) throw new RuntimeException('Table inconnue.');
                [$n, $last, $done] = dbm_copy(db(), dbm_connect($target), $table, (int)post('after', '0'));
                $out(['ok' => true, 'copied' => $n, 'after' => $last, 'done' => $done]);
            case 'finish':
                if (!$target || !maintenance_on()) throw new RuntimeException('Migration non démarrée.');
                $check = dbm_verify(db(), dbm_connect($target), $_SESSION['dbm_tables'] ?? []);
                $bad = array_filter($check, fn($c) => !$c['ok']);
                if ($bad) {
                    maintenance_set(false);
                    audit('database.migrate_failed', json_encode(array_values($bad)));
                    $out(['ok' => false, 'check' => $check, 'error' => 'Les nombres de lignes ne correspondent pas : OpenVigie reste sur SQLite.']);
                }
                dbm_switch($target);
                maintenance_set(false);
                audit('database.migrate_done', $target['host'] . '/' . $target['name']);
                unset($_SESSION['dbm_tables']);
                $out(['ok' => true, 'check' => $check]);
            case 'abort':
                maintenance_set(false);
                $out(['ok' => true]);
        }
        $out(['ok' => false, 'error' => 'Action inconnue'], 400);
    } catch (Throwable $e) {
        if (post('act') !== 'test') maintenance_set(false);
        $msg = $e->getMessage();
        $hints = ['[2002]' => 'Serveur MariaDB injoignable : vérifiez qu\'il est démarré, l\'adresse et le port.',
            '[1045]' => 'Utilisateur ou mot de passe refusé par MariaDB.',
            '[1049]' => 'Cette base n\'existe pas encore : créez-la (commandes de l\'étape 1).',
            '[1044]' => 'L\'utilisateur n\'a pas les droits sur cette base (GRANT ALL PRIVILEGES…).',
            '[2005]' => 'Nom de serveur inconnu.'];
        foreach ($hints as $code => $hint) if (str_contains($msg, $code)) { $msg = $hint . ' (' . $msg . ')'; break; }
        $out(['ok' => false, 'error' => $msg]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'rollback' && $override) {
    rename(db_override_file(), db_override_file() . '.desactive-' . date('Ymd-His'));
    audit('database.rollback', 'retour à la base de config.php');
    flash('OpenVigie utilise de nouveau la base définie dans config.php (SQLite). Les données de MariaDB sont conservées.');
    redirect(url('database'));
}

// ---- état actuel ----------------------------------------------------------
$version = $driver === 'mysql' ? (string)val('SELECT VERSION()') : 'SQLite ' . val('SELECT sqlite_version()');
$sqliteFile = $driver === 'sqlite' ? substr((string)cfg('db')['dsn'], 7) : '';
$size = $sqliteFile && is_file($sqliteFile) ? filesize($sqliteFile) + (is_file($sqliteFile . '-wal') ? filesize($sqliteFile . '-wal') : 0) : null;
$nAgents = (int)val('SELECT COUNT(*) FROM agents');
$counts = [];
foreach (['agents' => 'Postes', 'software' => 'Logiciels inventoriés', 'metrics' => 'Mesures (8 jours)', 'metrics_hourly' => 'Historique horaire', 'tasks' => 'Tâches', 'audit_log' => 'Journal d\'audit'] as $t => $l) {
    $counts[$l] = (int)val("SELECT COUNT(*) FROM $t");
}
$hasPdo = extension_loaded('pdo_mysql');
$phpv = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$suggestPass = rand_str(20, 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789');
$host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST);

layout_header('Base de données', 'database');
page_title('Base de données');
?>
<div class="grid g2">
  <div class="card">
    <h2>Base actuelle</h2>
    <dl class="kv">
      <dt>Moteur</dt><dd><b><?= $driver === 'mysql' ? 'MariaDB / MySQL' : 'SQLite' ?></b> <span class="muted"><?= h($version) ?></span></dd>
      <?php if ($size !== null): ?><dt>Taille</dt><dd><?= fmt_bytes($size) ?> <span class="muted small mono"><?= h($sqliteFile) ?></span></dd><?php endif; ?>
      <?php if ($override): ?><dt>Connexion</dt><dd class="mono small"><?= h($override['dsn']) ?> (<?= h((string)$override['user']) ?>)</dd>
        <dt>Depuis le</dt><dd><?= fmt_time((int)($override['switched_at'] ?? 0)) ?></dd><?php endif; ?>
      <?php foreach ($counts as $l => $n): ?><dt><?= h($l) ?></dt><dd><?= number_format($n, 0, ',', ' ') ?></dd><?php endforeach; ?>
      <?php $bk = backup_status(); ?>
      <dt>Dernière sauvegarde</dt><dd><?= !$bk ? '<span class="badge crit">aucune</span> <span class="small muted">(bin/backup.php, lancé chaque nuit)</span>'
        : (!empty($bk['ok']) ? fmt_time((int)$bk['at']) . ' <span class="small muted mono">' . h(basename((string)$bk['file'])) . ' · ' . fmt_bytes((int)$bk['size']) . '</span>'
        : '<span class="badge crit">échec</span> ' . fmt_time((int)$bk['at']) . ' <span class="small">' . h((string)($bk['error'] ?? '')) . '</span>') ?></dd>
    </dl>
  </div>
  <div class="card">
    <h2>Quelle base choisir ?</h2>
    <p><b>SQLite</b> convient très bien jusqu'à environ <b>300 postes</b> : rien à installer, sauvegarde par simple copie du dossier <span class="mono">data</span>.</p>
    <p><b>MariaDB</b> est recommandé au-delà, et indispensable vers 1000 postes et plus : les agents écrivent leurs mesures en parallèle sans se bloquer,
      et les pages restent rapides avec plusieurs millions de mesures.</p>
    <?php if ($driver === 'sqlite'): ?>
      <p class="flash <?= $nAgents >= 300 ? 'err' : 'info' ?>" style="margin:0">Votre parc compte <b><?= $nAgents ?></b> poste(s) :
        <?= $nAgents >= 300 ? 'le passage à MariaDB est recommandé.' : 'SQLite suffit pour l\'instant, mais vous pouvez migrer quand vous voulez.' ?></p>
    <?php else: ?>
      <p class="flash ok" style="margin:0">✓ OpenVigie utilise MariaDB / MySQL.</p>
    <?php endif; ?>
  </div>
</div>

<?php if ($override): ?>
<div class="card">
  <h2>Revenir à SQLite</h2>
  <p>La base SQLite d'origine a été conservée telle qu'elle était au moment de la migration. Revenir dessus fait <b>perdre tout ce qui a été enregistré depuis le
    <?= fmt_time((int)($override['switched_at'] ?? 0)) ?></b> (mesures, tâches, inventaires…). La base MariaDB n'est pas modifiée.</p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="act" value="rollback">
    <button class="danger" data-confirm="Revenir à l'ancienne base SQLite ? Les données enregistrées depuis la migration n'y figurent pas.">Revenir à SQLite</button></form>
</div>
<?php elseif ($driver === 'sqlite'): ?>
<div class="wizard">
  <div class="card step">
    <h2><span class="stepn">1</span> Installer MariaDB et l'extension PHP</h2>
    <p>Extension PHP <span class="mono">pdo_mysql</span> : <?= $hasPdo ? '<span class="badge ok">✓ installée</span>' : '<span class="badge crit">✗ absente</span>' ?></p>
    <p>Sur le serveur (Debian / Ubuntu), en root — MariaDB peut aussi être installé sur une autre machine :</p>
    <pre class="lib-code" id="cmd-install">apt install -y mariadb-server mariadb-client php<?= $phpv ?>-mysql
systemctl restart php<?= $phpv ?>-fpm 2>/dev/null || systemctl restart apache2

mariadb &lt;&lt;'SQL'
CREATE DATABASE openvigie CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'openvigie'@'localhost' IDENTIFIED BY '<?= h($suggestPass) ?>';
CREATE USER 'openvigie'@'127.0.0.1' IDENTIFIED BY '<?= h($suggestPass) ?>';
GRANT ALL PRIVILEGES ON openvigie.* TO 'openvigie'@'localhost';
GRANT ALL PRIVILEGES ON openvigie.* TO 'openvigie'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL</pre>
    <p><button type="button" class="sm" data-copy-el="cmd-install">Copier les commandes</button>
      <?php if (!$hasPdo): ?><span class="small muted">Rechargez cette page une fois l'extension installée.</span><?php endif; ?></p>
  </div>

  <div class="card step">
    <h2><span class="stepn">2</span> Se connecter à MariaDB</h2>
    <form id="dbm-form" onsubmit="return false">
      <div class="form-row">
        <div><label>Serveur</label><input name="host" value="127.0.0.1" class="w100"></div>
        <div style="flex:0 0 110px"><label>Port</label><input name="port" value="3306" class="w100"></div>
        <div><label>Base</label><input name="name" value="openvigie" class="w100"></div>
      </div>
      <div class="form-row">
        <div><label>Utilisateur</label><input name="user" value="openvigie" class="w100" autocomplete="off"></div>
        <div><label>Mot de passe</label><input name="pass" type="password" value="<?= h($suggestPass) ?>" class="w100" autocomplete="new-password"></div>
      </div>
      <p><button type="button" id="dbm-test" <?= $hasPdo ? '' : 'disabled' ?>>Tester la connexion</button> <span id="dbm-test-res"></span></p>
    </form>
  </div>

  <div class="card step" id="step3">
    <h2><span class="stepn">3</span> Copier les données et basculer</h2>
    <p>Pendant la copie (quelques secondes à quelques minutes selon le volume), OpenVigie passe en <b>maintenance</b> : les agents patientent
      et renvoient leurs informations ensuite, rien n'est perdu côté postes. La base SQLite n'est pas modifiée et reste disponible pour revenir en arrière.</p>
    <label class="inline" id="wipe-row" style="display:none"><input type="checkbox" id="dbm-wipe"> Remplacer les tables OpenVigie déjà présentes dans la base cible</label>
    <p><button type="button" class="primary" id="dbm-go" disabled>Lancer la migration</button></p>
    <div id="dbm-progress" style="display:none">
      <div class="bar big"><span id="dbm-bar" style="width:0"></span><em id="dbm-pct">0 %</em></div>
      <table class="small" id="dbm-tables"><thead><tr><th>Table</th><th class="num">Lignes</th><th style="width:45%">Progression</th><th>Vérification</th></tr></thead><tbody></tbody></table>
      <p id="dbm-msg"></p>
    </div>
  </div>
</div>
<script>
(function () {
  var CSRF = <?= json_encode(csrf_token()) ?>, form = document.getElementById('dbm-form');
  function $(i) { return document.getElementById(i); }
  function call(act, extra) {
    var fd = new FormData(form); fd.append('_csrf', CSRF); fd.append('ajax', '1'); fd.append('act', act);
    Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
    return fetch('index.php?p=database', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function esc(s) { return String(s).replace(/[&<>]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]; }); }
  function fmt(n) { return n.toLocaleString('fr-FR'); }
  var cp = document.querySelector('[data-copy-el]');
  if (cp) cp.addEventListener('click', function () { navigator.clipboard.writeText($(cp.dataset.copyEl).textContent); cp.textContent = 'Copié ✓'; });
  form.addEventListener('input', function () { $('dbm-go').disabled = true; });
  $('dbm-test').addEventListener('click', function () {
    $('dbm-test-res').innerHTML = '<span class="muted">Connexion…</span>';
    call('test').then(function (d) {
      if (!d.ok) { $('dbm-test-res').innerHTML = '<span class="badge crit">✗</span> ' + esc(d.error); return; }
      $('dbm-test-res').innerHTML = '<span class="badge ok">✓ Connecté</span> ' + esc(d.version) +
        (d.existing.length ? ' — <b>la base contient déjà des tables OpenVigie</b>' : ' — base vide, prête');
      $('wipe-row').style.display = d.existing.length ? '' : 'none';
      $('dbm-go').disabled = false;
    });
  });
  $('dbm-go').addEventListener('click', function () {
    if (!confirm('Lancer la migration vers MariaDB ? OpenVigie sera en maintenance pendant la copie.')) return;
    var go = $('dbm-go'); go.disabled = true; $('dbm-test').disabled = true;
    $('dbm-progress').style.display = ''; $('dbm-msg').textContent = 'Création du schéma…';
    call('prepare', { wipe: $('dbm-wipe').checked ? '1' : '0' }).then(function (d) {
      if (!d.ok) return fail(d.error);
      var tables = d.tables, total = 0, done = 0, tb = document.querySelector('#dbm-tables tbody');
      tables.forEach(function (t) {
        total += t.rows;
        tb.insertAdjacentHTML('beforeend', '<tr data-t="' + t.table + '"><td class="mono">' + t.table + '</td><td class="num">' + fmt(t.rows) +
          '</td><td><div class="bar"><span style="width:0"></span><em>0 %</em></div></td><td class="chk"></td></tr>');
      });
      var t0 = Date.now();
      function progress() {
        var p = total ? done * 100 / total : 100, el = (Date.now() - t0) / 1000;
        $('dbm-bar').style.width = p + '%'; $('dbm-pct').textContent = Math.floor(p) + ' %';
        $('dbm-msg').textContent = fmt(done) + ' / ' + fmt(total) + ' lignes copiées' + (done && p < 100 ? ' — environ ' + Math.ceil(el * (total - done) / done) + ' s restantes' : '');
      }
      function next(i) {
        if (i >= tables.length) return finish();
        var t = tables[i], row = tb.querySelector('[data-t="' + t.table + '"]'), copied = 0;
        (function batch(after) {
          call('copy', { table: t.table, after: after }).then(function (r) {
            if (!r.ok) return fail(r.error + ' (table ' + t.table + ')');
            copied += r.copied; done += r.copied; progress();
            var p = t.rows ? Math.min(100, copied * 100 / t.rows) : 100;
            row.querySelector('.bar span').style.width = p + '%'; row.querySelector('.bar em').textContent = Math.floor(p) + ' %';
            if (r.done) next(i + 1); else batch(r.after);
          }).catch(function (e) { fail('Erreur réseau : ' + e); });
        })(0);
      }
      function finish() {
        $('dbm-msg').textContent = 'Vérification…';
        call('finish').then(function (r) {
          (r.check || []).forEach(function (c) {
            tb.querySelector('[data-t="' + c.table + '"] .chk').innerHTML = c.ok ? '<span class="badge ok">✓</span>' : '<span class="badge crit">' + fmt(c.target) + ' / ' + fmt(c.source) + '</span>';
          });
          if (!r.ok) return fail(r.error);
          $('dbm-msg').innerHTML = '<span class="flash ok" style="display:block">✓ Migration terminée : OpenVigie utilise maintenant MariaDB. ' +
            'Les agents reprennent leurs envois automatiquement. <a href="index.php?p=database">Recharger la page</a></span>';
        });
      }
      progress(); next(0);
    }).catch(function (e) { fail('Erreur réseau : ' + e); });
  });
  function fail(msg) {
    call('abort');
    $('dbm-msg').innerHTML = '<span class="flash err" style="display:block">✗ ' + esc(msg) + '<br>La migration est annulée : OpenVigie continue sur SQLite, sans perte de données.</span>';
    $('dbm-go').disabled = false; $('dbm-test').disabled = false;
  }
})();
</script>
<?php endif; ?>
<?php layout_footer();
