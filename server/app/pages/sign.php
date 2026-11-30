<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Signature : relecture et signature, dans le navigateur, de tout ce que les agents exécuteront
require_role('tech');
$next = (string)($_GET['next'] ?? '');
if ($next === '' || !preg_match('/^index\.php\?/', $next)) $next = url('dashboard');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $user = current_user()['username'];
    $sig = (string)($_POST['sig'] ?? '');
    $id = (int)post('id');
    $ok = false;
    $err = 'Signature invalide : la clé ne correspond pas à celle enregistrée sur le serveur.';
    switch (post('type')) {
        case 'command':
            $req = row("SELECT * FROM sign_requests WHERE id = ? AND status = 'waiting'", [$id]);
            if (!$req) { $err = 'Demande introuvable ou déjà traitée.'; break; }
            if (post('act') === 'reject') {
                db_update('sign_requests', ['status' => 'rejected', 'signed_at' => time(), 'signed_by' => $user], 'id = ?', [$id]);
                q("UPDATE tasks SET status = 'cancelled', done_at = ?, output = ? WHERE sign_id = ? AND status = 'unsigned'", [time(), 'Signature refusée par ' . $user, $id]);
                audit('sign.reject', $req['summary']);
                $ok = true;
                break;
            }
            if ($ok = sig_verify((string)$req['envelope'], $sig)) {
                db_update('sign_requests', ['status' => 'signed', 'sig' => $sig, 'signed_at' => time(), 'signed_by' => $user], 'id = ?', [$id]);
                q("UPDATE tasks SET status = 'pending' WHERE sign_id = ? AND status = 'unsigned'", [$id]);
                audit('sign.command', $req['summary']);
            }
            break;
        case 'package':
            $p = row('SELECT * FROM packages WHERE id = ?', [$id]);
            if (!$p) { $err = 'Logiciel introuvable.'; break; }
            $blob = package_blob($p);
            if ($blob !== (string)($_POST['blob'] ?? '')) { $err = 'Le logiciel a été modifié entre-temps : rechargez la page.'; break; }
            if ($ok = sig_verify($blob, $sig)) {
                db_update('packages', ['manifest_blob' => $blob, 'manifest_sig' => $sig, 'signed_by' => $user, 'signed_at' => time()], 'id = ?', [$id]);
                audit('sign.package', $p['name']);
            }
            break;
        case 'agent':
            $blob = agent_release_blob();
            if ($blob !== (string)($_POST['blob'] ?? '')) { $err = 'Les binaires de l\'agent ont changé : rechargez la page.'; break; }
            if ($ok = sig_verify($blob, $sig)) {
                setting_set('agent_release_blob', $blob);
                setting_set('agent_release_sig', $sig);
                audit('sign.agent', (string)(agent_release_data()['version'] ?? ''));
            }
            break;
        case 'rustdesk':
            $blob = rustdesk_blob();
            if ($blob !== (string)($_POST['blob'] ?? '')) { $err = 'La configuration RustDesk a changé : rechargez la page.'; break; }
            if ($ok = sig_verify($blob, $sig)) {
                setting_set('rustdesk_blob', $blob);
                setting_set('rustdesk_sig', $sig);
                audit('sign.rustdesk', setting('rustdesk_host', ''));
            }
            break;
    }
    echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $err], JSON_UNESCAPED_UNICODE);
    exit;
}

$items = [];
if (signing_enabled()) {
    foreach (rows("SELECT * FROM sign_requests WHERE status = 'waiting' ORDER BY id") as $r) {
        $blob = command_blob($r);
        if ($blob === '') { db_update('sign_requests', ['status' => 'rejected'], 'id = ?', [$r['id']]); continue; }
        $items[] = ['type' => 'command', 'id' => (int)$r['id'], 'blob' => $blob, 'by' => $r['created_by'], 'at' => (int)$r['created_at']];
    }
    foreach (rows('SELECT * FROM packages ORDER BY name') as $p) {
        if (!package_signed($p)) $items[] = ['type' => 'package', 'id' => (int)$p['id'], 'blob' => package_blob($p), 'resign' => !empty($p['manifest_sig']), 'platform' => $p['platform']];
    }
    if (agent_release_data() !== null && !agent_release_signed()) $items[] = ['type' => 'agent', 'id' => 0, 'blob' => agent_release_blob()];
    if (setting('rustdesk_host', '') !== '' && !rustdesk_signed()) $items[] = ['type' => 'rustdesk', 'id' => 0, 'blob' => rustdesk_blob()];
}
$labels = ['command' => 'Commande', 'package' => 'Logiciel', 'agent' => 'Version de l\'agent', 'rustdesk' => 'Configuration RustDesk'];

layout_header('Signature', 'sign');
page_title('Signature <span class="badge">' . count($items) . '</span>', '<a class="btn" href="' . h($next) . '">Continuer sans signer →</a>');
?>
<?php if (!signing_enabled()): ?>
  <div class="card"><h2>La signature n'est pas activée</h2>
    <p>Activez-la dans <a href="<?= url('settings') ?>#signing">Réglages › Signature</a> : les postes refuseront alors tout script, logiciel ou mise à jour de l'agent
      qui n'a pas été signé avec votre clé, même si le serveur était piraté.</p></div>
<?php elseif (!$items): ?>
  <div class="card"><p>✓ Rien n'attend de signature.</p><p><a class="btn primary" href="<?= h($next) ?>">Continuer</a></p></div>
<?php else: ?>
  <?php include __DIR__ . '/_keypanel.php'; ?>
  <div class="sign-bar card">
    <label class="inline"><input type="checkbox" id="sg-all" checked> Tout sélectionner</label>
    <span class="muted small">Relisez chaque élément : c'est exactement ce que les postes exécuteront.</span>
    <button type="button" class="primary" id="sg-go" disabled>🔏 Signer la sélection</button>
  </div>
  <div id="sg-list">
  <?php foreach ($items as $i => $it): $env = json_decode($it['blob'], true); $d = $env['data'] ?? []; ?>
    <div class="card sign-item" data-type="<?= $it['type'] ?>" data-id="<?= $it['id'] ?>">
      <script type="application/json" class="sg-blob"><?= json_encode($it['blob'], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
      <div class="sign-head">
        <label class="inline"><input type="checkbox" class="sg-chk" checked></label>
        <span class="badge info"><?= h($labels[$it['type']]) ?></span>
        <?php if ($it['type'] === 'command'): $pl = $d['payload'] ?? []; ?>
          <b><?= h(TASK_TYPES[$d['type']] ?? $d['type']) ?><?= !empty($pl['name']) ? ' — ' . h($pl['name']) : '' ?></b>
          <span class="muted small">demandé par <?= h($it['by']) ?> <?= fmt_ago($it['at']) ?> · <?= count($env['targets']) ?> poste(s) · valable jusqu'au <?= date('d/m/Y H:i', (int)$env['exp']) ?></span>
        <?php elseif ($it['type'] === 'package'): ?>
          <b><?= h($d['name']) ?> <?= h($d['version']) ?></b> <?= platform_badge($it['platform']) ?>
          <span class="muted small"><?= $it['resign'] ? 'modifié depuis la dernière signature' : 'jamais signé' ?></span>
        <?php elseif ($it['type'] === 'agent'): ?>
          <b>OpenVigie Agent <?= h($d['version']) ?></b> <span class="muted small">les postes ne se mettront à jour qu'après signature</span>
        <?php else: ?>
          <b>Serveur <?= h($d['host']) ?></b>
        <?php endif; ?>
        <span class="sg-state"></span>
        <?php if ($it['type'] === 'command'): ?><button type="button" class="sm danger sg-reject" style="margin-left:auto">Refuser</button><?php endif; ?>
      </div>
      <div class="sign-body">
      <?php if ($it['type'] === 'command'): ?>
        <?php if ($d['type'] === 'script'): ?>
          <div class="small muted">Interpréteur : <b><?= h($pl['shell'] ?? '') ?></b> · exécuté en <?= ($pl['shell'] ?? '') === 'powershell' || ($pl['shell'] ?? '') === 'cmd' ? 'SYSTEM' : 'root' ?></div>
          <pre class="lib-code"><?= h((string)($pl['script'] ?? '')) ?></pre>
        <?php elseif ($d['type'] === 'uninstall_software'): ?>
          <p>Désinstaller « <b><?= h($pl['name'] ?? '') ?></b> »</p>
        <?php endif; ?>
        <details><summary class="small">Postes visés (<?= count($env['targets']) ?>)</summary><p class="small mono"><?= h(implode(', ', $env['hosts'] ?? [])) ?></p></details>
      <?php elseif ($it['type'] === 'package'): ?>
        <dl class="kv small">
          <dt>Installation</dt><dd><pre class="lib-code"><?= h($d['install_cmd']) ?></pre></dd>
          <?php if ($d['uninstall_cmd'] !== ''): ?><dt>Désinstallation</dt><dd><pre class="lib-code"><?= h($d['uninstall_cmd']) ?></pre></dd><?php endif; ?>
          <?php if ($d['has_file']): ?><dt>Fichier</dt><dd class="mono"><?= h($d['file_name']) ?> · <?= fmt_bytes($d['size']) ?><br>SHA-256 <?= h($d['sha256']) ?></dd><?php endif; ?>
          <?php if ($d['detect_type'] !== 'none'): ?><dt>Détection</dt><dd class="mono"><?= h($d['detect_type']) ?> : <?= h($d['detect_value']) ?></dd><?php endif; ?>
          <?php if ($d['update_cmd'] !== ''): ?><dt>Mise à jour</dt><dd><details><summary>commandes</summary><pre class="lib-code"><?= h($d['update_check'] . "\n" . $d['update_cmd']) ?></pre></details></dd><?php endif; ?>
        </dl>
      <?php elseif ($it['type'] === 'agent'): ?>
        <table class="small"><tbody><?php foreach ($d['files'] as $k => $h): ?><tr><td><?= h($k) ?></td><td class="mono"><?= h($h) ?></td></tr><?php endforeach; ?></tbody></table>
        <p class="small muted">Vérifiez que ces empreintes correspondent à celles affichées par <span class="mono">build.sh</span> lors de la compilation.</p>
      <?php else: ?>
        <dl class="kv small"><dt>Serveur ID</dt><dd class="mono"><?= h($d['host']) ?></dd><dt>Relais</dt><dd class="mono"><?= h($d['relay'] ?: '—') ?></dd>
          <dt>API</dt><dd class="mono"><?= h($d['api'] ?: '—') ?></dd><dt>Clé</dt><dd class="mono"><?= h($d['key']) ?></dd></dl>
      <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  <script>
  (function () {
    var CSRF = <?= json_encode(csrf_token()) ?>, NEXT = <?= json_encode($next) ?>;
    function $(i) { return document.getElementById(i); }
    function post(data) {
      var fd = new FormData(); fd.append('_csrf', CSRF);
      Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
      return fetch('index.php?p=sign', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }
    function items() { return Array.prototype.slice.call(document.querySelectorAll('.sign-item:not(.done)')); }
    function count() {
      var n = items().filter(function (x) { return x.querySelector('.sg-chk').checked; }).length;
      $('sg-go').textContent = '🔏 Signer la sélection (' + n + ')'; $('sg-go').disabled = !n || !window.PARC_KEY;
    }
    document.addEventListener('parc-key', count);
    document.addEventListener('change', function (e) { if (e.target.classList.contains('sg-chk')) count(); });
    $('sg-all').addEventListener('change', function () { items().forEach(function (x) { x.querySelector('.sg-chk').checked = $('sg-all').checked; }); count(); });
    function finish() { if (!items().length) setTimeout(function () { location.href = NEXT; }, 900); }
    document.querySelectorAll('.sg-reject').forEach(function (b) {
      b.addEventListener('click', function () {
        var it = b.closest('.sign-item');
        if (!confirm('Refuser cette commande ? Les tâches correspondantes seront annulées.')) return;
        post({ act: 'reject', type: 'command', id: it.dataset.id }).then(function (r) {
          if (r.ok) { it.classList.add('done'); it.querySelector('.sg-state').innerHTML = '<span class="badge">Refusée</span>'; count(); finish(); }
        });
      });
    });
    $('sg-go').addEventListener('click', function () {
      var list = items().filter(function (x) { return x.querySelector('.sg-chk').checked; });
      $('sg-go').disabled = true;
      (function next(i) {
        if (i >= list.length) { count(); finish(); return; }
        var it = list[i], blob = JSON.parse(it.querySelector('.sg-blob').textContent), st = it.querySelector('.sg-state');
        st.innerHTML = '<span class="muted small">signature…</span>';
        window.ParcSign.sign(window.PARC_KEY.key, blob).then(function (sig) {
          return post({ type: it.dataset.type, id: it.dataset.id, blob: blob, sig: sig });
        }).then(function (r) {
          if (r.ok) { it.classList.add('done'); st.innerHTML = '<span class="badge ok">✓ Signé</span>'; }
          else st.innerHTML = '<span class="badge crit">✗ ' + r.error + '</span>';
          next(i + 1);
        }).catch(function (e) { st.innerHTML = '<span class="badge crit">✗ ' + e.message + '</span>'; next(i + 1); });
      })(0);
    });
    count();
  })();
  </script>
<?php endif; ?>
<?php layout_footer();
